<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CounterAnalyzer.php';
require_once __DIR__ . '/../libs/CurveImage.php';
require_once __DIR__ . '/../libs/FollowError.php';
require_once __DIR__ . '/../libs/FormLayout.php';
require_once __DIR__ . '/../libs/Dismissed.php';
require_once __DIR__ . '/../libs/SavedState.php';
require_once __DIR__ . '/../libs/FormPanels.php';
require_once __DIR__ . '/../libs/RepeatedError.php';
require_once __DIR__ . '/../libs/GaugeAnalyzer.php';
require_once __DIR__ . '/../libs/RepairPlanner.php';
require_once __DIR__ . '/../libs/RepairEngine.php';
require_once __DIR__ . '/../libs/SymconAdapters.php';
require_once __DIR__ . '/../libs/ProtectedVariable.php';
require_once __DIR__ . '/../libs/JournalCare.php';
require_once __DIR__ . '/../libs/StoredTotals.php';
require_once __DIR__ . '/../libs/TotalsRepair.php';
require_once __DIR__ . '/../libs/ReplaceValues.php';
require_once __DIR__ . '/../libs/VariableUnit.php';

use ArchivDoktor\AnalyzerConfig;
use ArchivDoktor\CounterAnalyzer;
use ArchivDoktor\CurveImage;
use ArchivDoktor\Dismissed;
use ArchivDoktor\SavedState;
use ArchivDoktor\FormLayout;
use ArchivDoktor\FormPanels;
use ArchivDoktor\GaugeAnalyzer;
use ArchivDoktor\FollowError;
use ArchivDoktor\JournalCare;
use ArchivDoktor\ProtectedVariable;
use ArchivDoktor\ReplaceValues;
use ArchivDoktor\StoredTotals;
use ArchivDoktor\TotalsRepair;
use ArchivDoktor\RepairEngine;
use ArchivDoktor\RepairPlanner;
use ArchivDoktor\RepeatedError;
use ArchivDoktor\SymconArchive;
use ArchivDoktor\VariableUnit;

/**
 * Archiv-Doktor: prüft geloggte Zähler auf Lücken, Ausreißer, Versatz und Resets, normale
 * Messwerte auf unmögliche und auffällige Werte, und repariert sie auf Wunsch. Die Logik liegt in libs/, diese Klasse verbindet sie mit
 * Symcon (Konfiguration, Formular, Archiv, Journal).
 */
class ArchivDoktor extends IPSModule
{
    use FormLayout;
    use Dismissed;
    use SavedState;
    use FormPanels;
    use JournalCare;
    use TotalsRepair;
    use ReplaceValues;

    //Neuigkeiten und Links zum Repository nur, wenn es öffentlich ist
    protected const PUBLISHED = true;
    //Adresse des Forum-Threads. Leer = es gibt noch keinen, das Feedback-Panel entfällt
    protected const FORUM_URL = 'https://community.symcon.de/t/beta-modul-dg65-toolkit-archiv-doktor-fehler-im-archiv-finden-und-reparieren/145343';

    private const LIBRARY_GUID = '{D2DBF888-92DD-402E-A31E-4644F991625A}';
    private const REPO_URL = 'https://github.com/DG65/ArchivDoktor';
    //Neuigkeiten je Version, Texte englisch (Deutsch in locale.json)
    private const NEWS_VERSIONS = [
        '0.9.6' => [
            '• Fixed: daily counters that do not start at exactly 0 after midnight were reported as a drop every day.',
            '• Fixed: after a single wrong peak in a daily counter, a whole day could be suggested for shifting. Now only the peak is reported.'
        ],
        '0.9.5' => [
            '• Fixed: the check stopped right at the start on some Symcon systems (for example 9.1 on Windows).'
        ],
        '0.9.4' => [
            '• New: link to the forum thread for feedback, bugs and wishes.'
        ],
        '0.9.3' => [
            '• First public version (beta).'
        ]
    ];
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const EMS_GUID = '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}';
    private const BILLING_GUID = '{89A71AB6-CA57-4253-90A8-2613323DCF62}';
    /** Kleinste Objekt-ID, die Symcon vergibt */
    private const FIRST_ID = 10000;
    private const EMPTY_DATE = '{"year":0,"month":0,"day":0}';
    private const AGGREGATION_COUNTER = 1;
    private const DAY = 86400;
    //Höchstzahl Befunde je Lauf (Liste und Buffer bleiben bedienbar)
    private const MAX_FINDINGS = 300;
    //Höchstzahl je Variable bei automatischer Auswahl, damit eine Variable nicht alles verdrängt
    private const MAX_PER_VARIABLE = 10;
    //Hintergrundprüfung: so lange rechnet ein Abschnitt. Die Pause danach ist genauso lang,
    //damit andere Skripte ans Archiv kommen, aber höchstens MAX_PAUSE_MS: Eine große Variable rechnet minutenlang
    private const SLICE_SECONDS = 1.0;
    /** Grundaufwand je Variable, ausgedrückt in Werten */
    private const BASE_WEIGHT = 2000;
    /** Vorher wäre die Restzeit geraten */
    private const ETA_MIN_SECONDS = 10;
    private const ETA_MIN_SHARE = 0.03;
    private const PAUSE_MS = 300;
    private const MAX_PAUSE_MS = 5000;
    /** Erhöhen, sobald ältere gespeicherte Befunde oder Prüfstände nicht mehr passen */
    private const STATE_FORMAT = 1;
    /** Fortsetzen nach einem Neustart: Abstand der Sicherungen, Wartezeit, Höchstalter, Versuche */
    private const CHECKPOINT_SECONDS = 60;
    private const RESUME_DELAY_MS = 30000;
    private const RESUME_MAX_AGE = 3600;
    private const RESUME_ATTEMPTS = 3;
    //Nach so langer Zeit gilt ein Abschnitt als abgestürzt (länger als die Laufzeitgrenze von 600 s)
    private const GUARD_MS = 660000;
    //Größter Versatz, der noch verschoben wird (alle Werte landen im Journal)
    private const MAX_SHIFT_RECORDS = 20000;

    //Stunden- und Tageswerte neu berechnen: Abstand der Variablen, Wartezeit und Zahl der Versuche
    private const TOTALS_PAUSE_MS = 5000;
    private const TOTALS_RETRY_MS = 20000;
    private const TOTALS_TRIES = 10;
    /** So lange nach einer Reparatur rechnet Symcon womöglich noch */
    private const TOTALS_WAIT = 900;

    private const STATUS_ACTIVE = 102;
    private const STATUS_INACTIVE = 104;
    private const STATUS_NO_ARCHIVE = 201;
    private const STATUS_DATE_RANGE = 202;

    private const WARMUP_RECORDS = 60;
    /** So viele Tage nach dem Zeitraum wird höchstens weitergelesen */
    private const LOOKAHEAD_DAYS = 30;
    private const TYPE_NO_COUNTER = 'no_counter';
    //So viele Rücksprünge mitten im Bereich hat kein echter Zähler
    private const NO_COUNTER_FALLS = 3;
    //So viele verschiedene Ausschläge sind keine Fehler mehr, sondern das Wesen des Werts
    private const NATURAL_SPIKES = 5;

    private const TYPE_TEXT = [
        self::TYPE_NO_COUNTER         => 'Probably not a counter',
        FollowError::TYPE             => 'Follow-on error',
        CounterAnalyzer::TYPE_GAP     => 'Gap',
        CounterAnalyzer::TYPE_SPIKE   => 'Outlier',
        CounterAnalyzer::TYPE_GARBAGE => 'Implausible section (several values)',
        CounterAnalyzer::TYPE_SHIFT   => 'Temporary offset',
        CounterAnalyzer::TYPE_RESET   => 'Reset (permanent)',
        CounterAnalyzer::TYPE_DROP    => 'Drop (permanent)',
        CounterAnalyzer::TYPE_STEP_UP => 'Jump upwards (permanent)',
        GaugeAnalyzer::TYPE_RANGE       => 'Outside the range',
        GaugeAnalyzer::TYPE_GAUGE_SPIKE => 'Conspicuous single value',
        GaugeAnalyzer::TYPE_GAUGE_GAP   => 'Possible gap',
        RepeatedError::TYPE             => 'Recurring error value',
        StoredTotals::TYPE              => 'Hour and day values wrong'
    ];

    //Gruppen der Befunde, wichtigste zuerst, mit den Zeilenfarben von Symcon
    private const GROUPS = ['sure', 'check', 'totals', 'note'];
    private const GROUP_COLOR = ['sure' => '#C0FFC0', 'check' => '#FFFFC0', 'totals' => '#C0E0FF', 'note' => ''];
    private const STATE_COLOR = [
        RepairEngine::STATE_PENDING => '#FFC0C0',
        RepairEngine::STATE_FAILED  => '#FFC0C0',
        RepairEngine::STATE_UNDONE  => '#DFDFDF'
    ];
    //Die Listen wachsen mit, ab dieser Zeilenzahl wird gescrollt
    private const MAX_ROWS = 60;
    private const MAX_JOURNAL_ROWS = 40;
    //Kurve zum Befund: Werte davor und danach, höchstens so viele im Befund selbst
    private const CURVE_AROUND = 30;
    private const CURVE_INSIDE = 400;

    private const STATE_TEXT = [
        RepairEngine::STATE_PENDING => 'incomplete',
        RepairEngine::STATE_APPLIED => 'repaired',
        RepairEngine::STATE_FAILED  => 'failed',
        RepairEngine::STATE_UNDONE  => 'undone'
    ];

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyBoolean('AutoAll', true);
        $this->RegisterPropertyString('Variables', '[]');
        $this->RegisterPropertyInteger('MaxGap', 900);
        $this->RegisterPropertyFloat('GapMinEnergy', 0.05);
        $this->RegisterPropertyInteger('InterpolationStep', 300);
        $this->RegisterPropertyFloat('Tolerance', 0.001);
        $this->RegisterPropertyInteger('MaxExcursionHours', 168);
        $this->RegisterPropertyInteger('JournalCount', 20);
        $this->RegisterPropertyString('StartDate', self::EMPTY_DATE);
        $this->RegisterPropertyString('EndDate', self::EMPTY_DATE);

        $this->RegisterPropertyString('FormLayout', '[]');

        $this->registerPanelAttributes();
        $this->RegisterAttributeString('Dismissed', '[]');
        $this->RegisterAttributeString('OldPeriods', '[]');
        $this->registerSavedState();

        $this->SetBuffer('Findings', '[]');
        $this->SetBuffer('LastRange', '');
        $this->SetBuffer('Check', '');
        $this->SetBuffer('Current', '');
        $this->SetBuffer('Status', '');
        $this->SetBuffer('CurveID', '');
        $this->SetBuffer('Totals', '');
        $this->SetBuffer('Replace', '');
        $this->RegisterTimer('Totals', 0, 'ARDOK_ContinueTotals($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Check', 0, 'ARDOK_ContinueCheck($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }
        foreach ($this->getVariables() as $row) {
            $this->RegisterReference($row['VariableID']);
            if ($row['ReferenceID'] > 0) {
                $this->RegisterReference($row['ReferenceID']);
            }
        }

        $this->restoreState();

        $this->SetStatus($this->validateConfiguration());
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['elements'] as &$panel) {
            foreach ($panel['items'] ?? [] as $i => $item) {
                if (($item['name'] ?? '') === 'Variables') {
                    $rows = $this->variableRows();
                    $panel['items'][$i]['values'] = $rows;
                    $panel['items'][$i]['rowCount'] = max(5, min(self::MAX_ROWS, count($rows)));
                }
            }
        }
        unset($panel);
        $this->fillFields($form['elements'], ['AutoAllStatus' => ['caption' => $this->selectionStatus($this->ReadPropertyBoolean('AutoAll'))]]);
        $form['elements'] = array_merge(
            $this->topPanels(),
            $this->applyLayout($form['elements']),
            array_values(array_filter([$this->layoutPanel(), $this->forumPanel(), $this->licensePanel()]))
        );
        $fields = array_merge($this->findingFields($this->loadFindings()), $this->dismissedFields(), $this->journalFields());
        if ($this->GetBuffer('Status') !== '') {
            $fields['CheckStatus'] = ['caption' => $this->GetBuffer('Status')];
        }
        $check = json_decode($this->GetBuffer('Check'), true);
        if (is_array($check)) {
            $fields = array_merge($fields, $this->runningFields(true));
            [$percent, $text] = $this->progressState($check);
            $fields['Progress'] = ['visible' => true, 'current' => $percent];
            $fields['ProgressText'] = ['visible' => true, 'caption' => $text];
        }
        $this->fillFields($form['actions'], $fields);
        $form['actions'] = $this->applyLayout($form['actions']);
        return json_encode($form);
    }

    /**
     * Trägt die Werte in die benannten Elemente ein, auch in Zeilen und Aufklappbereichen.
     */
    private function fillFields(array &$items, array $fields): void
    {
        foreach ($items as &$item) {
            $item = array_merge($item, $fields[$item['name'] ?? ''] ?? []);
            if (isset($item['items'])) {
                $this->fillFields($item['items'], $fields);
            }
        }
    }

    /**
     * Zeigt sofort, was der gerade gesetzte Haken „Alle geloggten Variablen prüfen“ bewirkt.
     */
    public function ShowSelection(bool $AutoAll)
    {
        $this->UpdateFormField('AutoAllStatus', 'caption', $this->selectionStatus($AutoAll));
    }

    /**
     * Statuszeile: Archiv gefunden? Wie viele Variablen werden geprüft?
     */
    private function selectionStatus(bool $auto): string
    {
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0) {
            return $this->Translate('⛔ No archive found. Without the archive there is nothing to check.');
        }
        if (!$auto) {
            $count = count(array_filter($this->getVariables(), function ($row)
            {
                return !$row['Skip'];
            }));
            return ($count > 0 ? 'ℹ️ ' : '⚠️ ') . sprintf($this->Translate('Automatic selection is off. Variables to check from "Fine tuning": %d.'), $count);
        }
        $logged = count(AC_GetAggregationVariables($archiveID, false));
        $checked = count($this->automaticRows($archiveID, time() - 7 * self::DAY));
        return ($checked > 0 ? '✅ ' : '⚠️ ') . sprintf($this->Translate('Archive #%d found: %d logged variables, %d of them are checked over the last 7 days. Left out: texts, switches, states without a unit, variables without new values and those set to "Do not check".'), $archiveID, $logged, $checked);
    }

    private function updateFields(array $fields): void
    {
        foreach ($fields as $name => $parameters) {
            foreach ($parameters as $parameter => $value) {
                $this->UpdateFormField($name, $parameter, is_array($value) ? json_encode($value) : $value);
            }
        }
    }

    /**
     * Prüft die letzten $Days Tage bis jetzt.
     */
    public function AnalyzeDays(int $Days)
    {
        $to = time();
        return $this->AnalyzeRange($to - max(1, $Days) * self::DAY, $to);
    }

    /**
     * Prüft den in der Konfiguration gespeicherten Zeitraum (ganze Tage).
     */
    public function AnalyzeConfigured()
    {
        $from = $this->parseDate($this->ReadPropertyString('StartDate'), false);
        $to = $this->parseDate($this->ReadPropertyString('EndDate'), true);
        if ($from === null || $to === null) {
            $this->popup($this->Translate('Please enter From and To first and apply the changes.'), '⚠️');
            return [];
        }
        if ($from > $to) {
            $this->popup($this->Translate('The start date is after the end date.'), '⚠️');
            return [];
        }
        return $this->AnalyzeRange($from, min($to, time()));
    }

    /**
     * Prüft den Zeitraum. Ändert nichts am Archiv. Bei automatischer Auswahl läuft die Prüfung
     * im Hintergrund (Timer) und die Rückgabe ist leer, das Ergebnis liefert GetFindings().
     *
     * @return array Befunde (auch für Skripte)
     */
    public function AnalyzeRange(int $From, int $To)
    {
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0) {
            $this->popup($this->Translate('No archive instance found.'), '⚠️');
            return [];
        }
        $From = max(1, $From);
        if ($To <= $From) {
            $this->popup($this->Translate('The time range is empty.'), '⚠️');
            return [];
        }
        if ($this->GetBuffer('Totals') !== '') {
            $this->popup($this->Translate('Hour and day values are already being recalculated, please wait.'), '⚠️');
            return [];
        }
        $auto = $this->ReadPropertyBoolean('AutoAll');
        $rows = $auto ? $this->automaticRows($archiveID, $From) : $this->getVariables();
        if (count($rows) == 0) {
            $this->popup($auto ? $this->Translate('No logged variable found.') : $this->Translate('No variable entered'), '⚠️');
            return [];
        }
        $this->SetBuffer('Filter', '');
        $this->SetBuffer('Current', '');
        $this->SetBuffer('LastRange', json_encode([$From, $To]));
        $this->SetBuffer('Status', '');
        $this->storeFindings([]);
        $this->updateFields($this->runningFields(true));
        $this->saveCheck([
            'rows'     => array_values($rows),
            'weights'  => $this->weights($archiveID, array_values($rows), $From, $To),
            'started'  => time(),
            'position' => 0,
            'from'     => $From,
            'to'       => $To,
            'findings' => [],
            'notes'    => $this->ignoredRows(),
            'checked'  => 0,
            'resets'   => 0,
            'gaps'     => 0,
            'hidden'   => 0,
            'dismissed' => 0,
            'fresh'    => $this->freshlyRepaired()
        ], true);
        $this->progress(0, true, $this->Translate('The time left is being calculated ...'));
        if ($auto) {
            $this->showStatus(sprintf($this->Translate('Check of %d variables is running in the background ...'), count($rows)));
            $this->SetTimerInterval('Check', self::PAUSE_MS);
            return [];
        }
        while ($this->GetBuffer('Check') !== '') {
            $this->ContinueCheck();
        }
        return $this->loadFindings();
    }

    /**
     * Nächster Abschnitt der laufenden Prüfung, wird vom Timer aufgerufen.
     */
    public function ContinueCheck()
    {
        //Bricht PHP diesen Abschnitt hart ab (Speicher, Laufzeit), geht es damit trotzdem weiter
        $this->SetTimerInterval('Check', self::GUARD_MS);
        //Eine Variable mit Millionen Werten braucht länger als die übliche Laufzeitgrenze.
        //Nicht jedes Symcon kennt die Funktion, der Aufruf bräche die Prüfung sonst ab (Forum, Symcon 9.1 unter Windows)
        if (function_exists('set_time_limit')) {
            set_time_limit(600);
        }
        $check = json_decode($this->GetBuffer('Check'), true);
        $archiveID = $this->getArchiveID();
        if (!is_array($check) || $archiveID == 0) {
            $this->SetTimerInterval('Check', 0);
            $this->clearCheck();
            $this->progress(100, false);
            return;
        }
        $crashed = (int) $this->GetBuffer('Current');
        if ($crashed > 0) {
            $check['skip'][] = $crashed;
            $check['notes'][] = sprintf($this->Translate('#%d: The check was aborted by the system (memory or time), the variable is left out.'), $crashed);
            //Gleich sichern, falls eine zweite Variable im selben Abschnitt scheitert
            $this->saveCheck($check);
        }
        $skip = $check['skip'] ?? [];
        $total = count($check['rows']);
        $start = microtime(true);
        while ($check['position'] < $total && microtime(true) - $start < self::SLICE_SECONDS) {
            $row = $check['rows'][$check['position']];
            if (in_array((int) $row['VariableID'], $skip, true)) {
                $check['position']++;
                continue;
            }
            $this->SetBuffer('Current', (string) $row['VariableID']);
            try {
                $result = $this->checkRow($archiveID, $row, $check['from'], $check['to'], function (float $part) use ($check)
                {
                    $this->showProgress($check, $part);
                }, !in_array((int) $row['VariableID'], $check['fresh'] ?? [], true));
                $check['findings'] = array_merge($check['findings'], $result['findings']);
                $check['notes'] = array_merge($check['notes'], $result['notes']);
                $check['checked'] += $result['checked'];
                $check['resets'] += $result['resets'];
                $check['gaps'] += $result['gaps'];
                $check['hidden'] += $result['hidden'];
                $check['dismissed'] += $result['dismissed'];
            } catch (\Throwable $e) {
                //Eine fehlerhafte Variable darf die übrigen nicht aufhalten
                $check['notes'][] = sprintf($this->Translate('#%d: ERROR – %s'), $row['VariableID'], $this->Translate($e->getMessage()));
            }
            $check['position']++;
        }
        $this->SetBuffer('Current', '');
        $check['findings'] = $this->mostImportant($check['findings'], self::MAX_FINDINGS, $check['hidden']);
        if ($check['position'] < $total) {
            $this->saveCheck($check);
            $this->showProgress($check);
            $this->showStatus(sprintf($this->Translate('Check is running in the background: %d of %d variables, %d finding(s) so far'), $check['position'], $total, count($check['findings'])));
            $this->SetTimerInterval('Check', self::pause(microtime(true) - $start));
            return;
        }

        //Zweiter Durchgang: Haben andere Zähler die gefundenen Fehlwerte übernommen?
        if (!isset($check['sources'])) {
            $check['sources'] = $this->errorSources($archiveID, $check['findings'], $check['from'], $check['to']);
            $check['counters'] = count($check['sources']) > 0 ? $this->loggedCounters($archiveID, min(array_column($check['sources'], 'TS'))) : [];
            $check['next'] = 0;
            $check['follow'] = [];
        }
        while ($check['next'] < count($check['counters'])) {
            if (microtime(true) - $start >= self::SLICE_SECONDS) {
                $this->saveCheck($check);
                $this->progress(99, true, '99 % · ' . $this->Translate('almost done'));
                $this->showStatus(sprintf($this->Translate('Looking for the same errors in other counters: %d of %d'), $check['next'], count($check['counters'])));
                $this->SetTimerInterval('Check', self::pause(microtime(true) - $start));
                return;
            }
            $variableID = $check['counters'][$check['next']++];
            if (in_array($variableID, $skip, true)) {
                continue;
            }
            $this->SetBuffer('Current', (string) $variableID);
            try {
                $check['follow'] = array_merge($check['follow'], $this->followErrors($archiveID, $variableID, $check['sources'], $check['findings']));
            } catch (\Throwable $e) {
                $check['notes'][] = sprintf($this->Translate('#%d: ERROR – %s'), $variableID, $this->Translate($e->getMessage()));
            }
            $this->SetBuffer('Current', '');
        }
        //Erst einordnen, dann weglassen: Sonst käme statt des Folgefehlers der allgemeine Hinweis zurück
        $before = $check['dismissed'];
        $check['findings'] = $this->withoutDismissed($this->withFollowErrors($check['findings'], $check['follow']), $check['dismissed']);
        $check['findings'] = $this->guard($check['findings']);
        $follow = count($check['follow']) - ($check['dismissed'] - $before);
        if ($follow > 0) {
            $check['notes'][] = sprintf($this->Translate('%d follow-on error(s): other counters have taken over a wrong value.'), $follow);
        }

        $this->SetTimerInterval('Check', 0);
        $this->clearCheck();
        $this->progress(100, false);
        $this->storeFindings($check['findings']);
        $summary = sprintf($this->Translate('%d finding(s) in %d variable(s), %s to %s.'), count($check['findings']), $check['checked'], date('d.m.Y H:i', $check['from']), date('d.m.Y H:i', $check['to']));
        if ($check['resets'] > 0) {
            $check['notes'][] = sprintf($this->Translate('%d counter resets are not listed (e.g. daily counters), they do no harm.'), $check['resets']);
        }
        if ($check['gaps'] > 0) {
            $check['notes'][] = sprintf($this->Translate('%d possible gaps in measured values are not listed, there is nothing to repair.'), $check['gaps']);
        }
        if ($check['dismissed'] > 0) {
            $check['notes'][] = sprintf($this->Translate('%d finding(s) marked as no error are not listed.'), $check['dismissed']);
        }
        if ($check['hidden'] > 0) {
            $check['notes'][] = sprintf($this->Translate('%d less important findings are not listed. Repair the listed ones first or check a shorter time range.'), $check['hidden']);
        }
        $this->showStatus($summary);
        $this->popup(implode("\n", array_merge([$summary], $check['notes'])), '✅');
    }

    /**
     * Fehlwerte, die ein anderer Zähler übernommen haben kann: aus den Befunden und aus dem Journal,
     * denn nach der Reparatur steht die Ursache nicht mehr im Archiv.
     *
     * @return array [['VariableID', 'TS', 'Jump', 'Unit'], ...]
     */
    private function errorSources(int $archiveID, array $findings, int $from, int $to): array
    {
        $candidates = [];
        foreach ($findings as $finding) {
            $candidates[] = [(int) $finding['VariableID'], FollowError::rise($finding)];
        }
        $archive = new SymconArchive($archiveID);
        $journal = $this->journal();
        foreach ($journal->listEntries() as $head) {
            $variableID = (int) $head['VariableID'];
            if ($head['State'] !== RepairEngine::STATE_APPLIED || $this->checkVariable($archiveID, $variableID) !== ''
                || AC_GetAggregationType($archiveID, $variableID) != self::AGGREGATION_COUNTER) {
                continue;
            }
            foreach ($journal->load($head['ID'])['Blocks'] ?? [] as $block) {
                if (count($block['Removed']) != 1 || count($block['Added']) != 0 || $block['From'] < $from || $block['From'] > $to) {
                    continue;
                }
                [$ts, $value] = $block['Removed'][0];
                $before = $archive->readBefore($variableID, (int) $ts, 1);
                $after = $archive->readAfter($variableID, (int) $ts, (int) $ts + self::DAY, 1);
                if (count($before) == 1 && $value > $before[0][1]) {
                    $candidates[] = [$variableID, [(int) $ts, $value - $before[0][1]]];
                } elseif (count($after) > 0) {
                    $candidates[] = [$variableID, [$after[0][0], $after[0][1] - $value]];
                }
            }
        }
        $sources = [];
        foreach ($candidates as [$variableID, $rise]) {
            $unit = VariableUnit::read($variableID);
            if ($rise !== null && $rise[1] >= FollowError::minJump($unit)) {
                $sources[] = ['VariableID' => $variableID, 'TS' => $rise[0], 'Jump' => $rise[1], 'Unit' => $unit];
            }
        }
        return $sources;
    }

    /**
     * Alle geloggten Zähler, auch die nicht eingetragenen, außer den bewusst ausgelassenen.
     */
    private function loggedCounters(int $archiveID, int $since): array
    {
        $skip = array_column(array_filter($this->getVariables(), function ($row)
        {
            return $row['Skip'];
        }), 'VariableID');
        $ids = [];
        foreach (AC_GetAggregationVariables($archiveID, false) as $entry) {
            $variableID = (int) $entry['VariableID'];
            if ($entry['AggregationType'] == self::AGGREGATION_COUNTER && !in_array($variableID, $skip)
                && (($entry['LastTime'] ?? 0) == 0 || $entry['LastTime'] >= $since) && $this->checkVariable($archiveID, $variableID) === '') {
                $ids[] = $variableID;
            }
        }
        return $ids;
    }

    private function followErrors(int $archiveID, int $variableID, array $sources, array $findings): array
    {
        $archive = new SymconArchive($archiveID);
        $unit = VariableUnit::read($variableID);
        $integer = IPS_GetVariable($variableID)['VariableType'] == 1;
        $own = array_filter($findings, function ($f) use ($variableID)
        {
            return $f['VariableID'] == $variableID && !in_array($f['Type'], [CounterAnalyzer::TYPE_STEP_UP, CounterAnalyzer::TYPE_GAP], true);
        });
        $own = array_merge($own, array_values($this->dismissedPlaces($variableID)));
        $result = [];
        foreach ($sources as $source) {
            $ratio = FollowError::ratio($source['Unit'], $unit);
            if ($source['VariableID'] == $variableID || $ratio === null) {
                continue;
            }
            $start = FollowError::windowStart($source['TS']);
            $around = $archive->read($variableID, $start, FollowError::windowEnd($source['TS']));
            if (count($around) == 0) {
                continue;
            }
            $found = FollowError::find(
                $archive->readBefore($variableID, $start, self::WARMUP_RECORDS),
                $around,
                $source['TS'],
                $source['Jump'] * $ratio,
                FollowError::minJump($unit),
                max(0.02, 0.02 * $ratio, $integer ? 1.0 : 0.0)
            );
            if ($found === null) {
                continue;
            }
            [$a, $b, $offset] = $found;
            foreach ($own as $f) {
                //Hat der Zähler dort schon einen eigenen, reparierbaren Befund, genügt der
                if (($b[0] >= $f['From'] && $b[0] <= $f['To']) || $b[0] == $f['ReturnTS']) {
                    continue 2;
                }
            }
            $result[$b[0]] = $this->followFinding($archive, $variableID, $a, $b, $offset, $source);
        }
        return array_values($result);
    }

    /**
     * Verfolgt das falsche Niveau, bis der Zähler wieder zurückfällt. Steht er heute noch dort,
     * hilft eine Reparatur im Archiv nicht: Der nächste Messwert brächte den Sprung zurück.
     */
    private function followFinding(SymconArchive $archive, int $variableID, array $a, array $b, float $offset, array $source): array
    {
        $records = [$a, $b];
        $last = $b;
        $end = null;
        $now = time();
        for ($start = $b[0] + 1; $start <= $now && $end === null && count($records) <= self::MAX_SHIFT_RECORDS + 1; $start += self::DAY) {
            foreach ($archive->read($variableID, $start, min($now, $start + self::DAY - 1)) as $r) {
                $records[] = $r;
                if ($last[1] - $r[1] >= 0.5 * $offset) {
                    $end = $r;
                    break;
                }
                $last = $r;
            }
        }
        $count = count($records) - ($end === null ? 1 : 2);
        $action = CounterAnalyzer::ACTION_NONE;
        if ($end !== null && $count <= self::MAX_SHIFT_RECORDS) {
            $action = $count == 1 ? CounterAnalyzer::ACTION_DELETE : CounterAnalyzer::ACTION_SHIFT;
        }
        return [
            'Type'        => FollowError::TYPE,
            'Action'      => $action,
            'Sure'        => false,
            'From'        => $b[0],
            'To'          => $last[0],
            'Count'       => $count,
            'Offset'      => -$offset,
            'AnchorTS'    => $a[0],
            'AnchorValue' => $a[1],
            'FirstValue'  => $b[1],
            'ReturnTS'    => $end[0] ?? 0,
            'ReturnValue' => $end[1] ?? 0.0,
            'CtxFrom'     => $a[0],
            'CtxTo'       => $end[0] ?? $last[0],
            'CtxHash'     => CounterAnalyzer::hashRecords($records),
            'VariableID'  => $variableID,
            'ID'          => $variableID . '_' . $b[0] . '_' . FollowError::TYPE,
            'Repair'      => false,
            'SourceID'    => $source['VariableID'],
            'SourceTS'    => $source['TS']
        ];
    }

    /**
     * Ordnet Folgefehler hinter ihrer Ursache ein. Sie ersetzen den allgemeinen Hinweis auf
     * denselben Sprung ("bleibend" oder "Lücke").
     */
    private function withFollowErrors(array $findings, array $follow): array
    {
        $out = [];
        $open = $follow;
        foreach ($findings as $finding) {
            foreach ($follow as $f) {
                if ($f['VariableID'] == $finding['VariableID']
                    && (($finding['Type'] === CounterAnalyzer::TYPE_STEP_UP && $finding['From'] == $f['From'])
                    || ($finding['Type'] === CounterAnalyzer::TYPE_GAP && $finding['ReturnTS'] == $f['From']))) {
                    continue 2;
                }
            }
            $out[] = $finding;
            $rise = FollowError::rise($finding);
            foreach ($open as $i => $f) {
                if ($rise !== null && $f['SourceID'] == $finding['VariableID'] && $f['SourceTS'] == $rise[0]) {
                    $out[] = $f;
                    unset($open[$i]);
                }
            }
        }
        //Ursache schon repariert, sie steht nur noch im Journal
        return array_merge(array_values($open), $out);
    }

    /**
     * Bricht die laufende Prüfung ab.
     */
    public function StopCheck()
    {
        $running = $this->GetBuffer('Check') !== '';
        $this->SetTimerInterval('Check', 0);
        $this->clearCheck();
        $this->progress(100, false);
        $text = $running ? $this->Translate('The check was stopped.') : $this->Translate('No check is running.');
        $this->showStatus($text);
        $this->popup($text);
    }

    /**
     * Befunde der letzten Prüfung, für Skripte.
     */
    public function GetFindings()
    {
        return $this->loadFindings();
    }

    /**
     * Prüft eine Variable.
     *
     * @return array ['findings', 'notes', 'checked' => 0|1, 'resets', 'hidden']
     */
    private function checkRow(int $archiveID, array $row, int $from, int $to, callable $progress, bool $withTotals = true): array
    {
        $variableID = (int) $row['VariableID'];
        $auto = $row['Auto'] ?? false;
        $result = ['findings' => [], 'notes' => [], 'checked' => 0, 'resets' => 0, 'gaps' => 0, 'hidden' => 0, 'dismissed' => 0];
        $problem = $this->checkVariable($archiveID, $variableID);
        if ($problem !== '') {
            $result['notes'][] = '#' . $variableID . ': ' . $problem;
            return $result;
        }
        $result['checked'] = 1;
        $compacted = function_exists('AC_GetCompaction') && count(AC_GetCompaction($archiveID, $variableID)) > 0;
        $counter = AC_GetAggregationType($archiveID, $variableID) == self::AGGREGATION_COUNTER;
        $unit = VariableUnit::read($variableID);
        $range = $auto ? VariableUnit::physicalRange($unit) : $this->valueRange($row);
        if (!$auto) {
            if ($compacted) {
                $result['notes'][] = sprintf($this->Translate('#%d: Compaction is configured for this variable. Compacted periods can look like gaps.'), $variableID);
            }
            if (!$counter && $range === null) {
                $result['notes'][] = sprintf($this->Translate('#%d: The smallest value must be below the largest. The range is not checked.'), $variableID);
            }
        }

        $config = $this->analyzerConfig($row, self::MAX_FINDINGS);
        $filled = $counter
            ? RepairEngine::filledPoints($this->journal(), $variableID)
            : [];
        $analyzer = $counter ? new CounterAnalyzer($config, $filled) : new GaugeAnalyzer($config, ...($range ?? [null, null]));
        $totals = $withTotals ? $this->storedTotals($archiveID, $variableID, $counter, $from, $to) : null;
        $archive = new SymconArchive($archiveID);
        $step = $auto ? 30 * self::DAY : self::DAY;
        $this->feed($archive, $variableID, $from, $to, $analyzer, $totals, $step, $progress);
        $all = $analyzer->finish();
        if ($analyzer instanceof CounterAnalyzer && $analyzer->isDaily() && $this->hasDoubtfulFall($all)) {
            //Tageszähler, der nicht bei 0 anfängt: mit diesem Wissen noch einmal, sonst wäre jeder Tag ein Rücksprung
            $analyzer = new CounterAnalyzer($config, $filled, true);
            $this->feed($archive, $variableID, $from, $to, $analyzer, null, $step, $progress);
            $all = $analyzer->finish();
        }
        $found = array_values(array_filter($this->trimParts($all, $from, $to), function ($finding) use ($from, $to)
        {
            return $finding['To'] >= $from && $finding['From'] <= $to;
        }));
        if (VariableUnit::isJumpy($unit)) {
            $found = array_values(array_filter($found, function ($finding)
            {
                return $finding['Type'] !== RepeatedError::TYPE;
            }));
        }
        if ($auto) {
            $found = $counter ? $this->withoutFalseCounter($found) : $this->withoutNaturalSpikes($found);
        }
        foreach ($found as $finding) {
            if ($auto) {
                //Lücken bei Messwerten lassen sich nicht reparieren, eine Zahl genügt
                if ($finding['Type'] === GaugeAnalyzer::TYPE_GAUGE_GAP) {
                    $result['gaps'] += $compacted ? 0 : 1;
                    continue;
                }
                if ($finding['Type'] === CounterAnalyzer::TYPE_RESET) {
                    $result['resets']++;
                    continue;
                }
                //Strom und Leistung springen von Natur aus, verdichtete Zeiträume sehen wie Lücken aus
                if (($finding['Type'] === GaugeAnalyzer::TYPE_GAUGE_SPIKE && VariableUnit::isJumpy($unit))
                    || ($compacted && $finding['Type'] === CounterAnalyzer::TYPE_GAP)) {
                    continue;
                }
            }
            $finding['VariableID'] = $variableID;
            $finding['ID'] = $variableID . '_' . $finding['From'] . '_' . $finding['Type'];
            $finding['Repair'] = false;
            if ($finding['Action'] === CounterAnalyzer::ACTION_SHIFT && $finding['Count'] > self::MAX_SHIFT_RECORDS) {
                $finding['Action'] = CounterAnalyzer::ACTION_NONE;
                $finding['Sure'] = false;
            }
            $result['findings'][] = $finding;
        }
        $wrong = $totals !== null ? $totals->finish() : null;
        $wrongTotals = $wrong === null ? [] : [array_merge($wrong, [
            'VariableID' => $variableID,
            'ID'         => $variableID . '_' . StoredTotals::TYPE,
            'Repair'     => false,
            'Direct'     => $this->hasDirectCompaction($variableID)
        ])];
        //Vor der Begrenzung, damit Markierte den übrigen keinen Platz wegnehmen
        $result['findings'] = $this->withoutDismissed($result['findings'], $result['dismissed']);
        if ($auto) {
            $result['findings'] = $this->mostImportant($result['findings'], self::MAX_PER_VARIABLE, $result['hidden']);
        } elseif ($analyzer->isTruncated()) {
            $result['notes'][] = sprintf($this->Translate('#%d: More than %d findings, not all are shown. Reduce the time range or check the thresholds.'), $variableID, self::MAX_FINDINGS);
        }
        //Ein Befund je Variable, er nimmt den übrigen keinen Platz weg
        $result['findings'] = array_merge($result['findings'], $this->withoutDismissed($wrongTotals, $result['dismissed']));
        $this->SendDebug('Analysis', '#' . $variableID . ': ' . $analyzer->getRecordCount() . ' values checked', 0);
        return $result;
    }

    /**
     * Liest den Zeitraum und übergibt ihn an die Prüfung, bei Bedarf auch an den Vergleich der Tageswerte.
     */
    private function feed(SymconArchive $archive, int $variableID, int $from, int $to, $analyzer, ?StoredTotals $totals, int $step, callable $progress): void
    {
        $push = function (array $r) use ($analyzer, $totals)
        {
            $analyzer->push($r[0], $r[1]);
            if ($totals !== null) {
                $totals->push($r[0], $r[1]);
            }
        };
        //Einige Werte davor zum Vergleichen, sonst fehlt am Anfang des Zeitraums der Maßstab
        foreach ($archive->readBefore($variableID, $from, self::WARMUP_RECORDS) as $r) {
            $push($r);
        }
        $shown = $from;
        foreach ($archive->stream($variableID, $from, $to) as $r) {
            $push($r);
            if ($r[0] - $shown >= $step) {
                $shown = $r[0];
                $progress(min(1.0, ($shown - $from) / max(1, $to - $from)));
            }
        }
        //Ebenso danach, sonst sieht ein Fehlwert kurz vor dem Ende wie ein bleibender Sprung aus
        foreach ($archive->readAfter($variableID, $to, min(time(), $to + self::LOOKAHEAD_DAYS * self::DAY), self::WARMUP_RECORDS) as $r) {
            $push($r);
        }
    }

    /**
     * Gibt es Befunde, die vom täglichen Zurücksetzen kommen können?
     */
    private function hasDoubtfulFall(array $findings): bool
    {
        return count(array_diff(array_column($findings, 'Type'), [CounterAnalyzer::TYPE_RESET, CounterAnalyzer::TYPE_GAP])) > 0;
    }

    /**
     * Wiederkehrende Fehlerwerte: Stellen vor und nach dem Zeitraum zählen zum Erkennen mit, gelöscht
     * wird nur im Zeitraum.
     */
    private function trimParts(array $findings, int $from, int $to): array
    {
        $out = [];
        foreach ($findings as $finding) {
            if (isset($finding['Parts'])) {
                $parts = array_values(array_filter($finding['Parts'], function ($part) use ($from, $to)
                {
                    return $part['From'] >= $from && $part['From'] <= $to;
                }));
                if (count($parts) == 0) {
                    continue;
                }
                $finding['Total'] = count($parts);
                $finding['Parts'] = array_slice($parts, 0, RepeatedError::MAX_PARTS);
                $finding['Count'] = count($finding['Parts']);
                $finding['From'] = $parts[0]['From'];
                $finding['To'] = $finding['Parts'][$finding['Count'] - 1]['To'];
            }
            $out[] = $finding;
        }
        return $out;
    }

    /**
     * Manche Variablen sind als Zähler geloggt, fallen aber ständig mitten im Bereich, z. B. eine
     * Anzahl pro Tag. Dort wären gute Werte "Ausreißer", deshalb bleibt nur ein Hinweis.
     */
    private function withoutFalseCounter(array $findings): array
    {
        $falls = array_values(array_filter($findings, function ($f)
        {
            return !in_array($f['Type'], [CounterAnalyzer::TYPE_GAP, CounterAnalyzer::TYPE_STEP_UP, CounterAnalyzer::TYPE_RESET], true)
                && $f['FirstValue'] > 0.05 * $f['AnchorValue'] && $f['FirstValue'] < 0.99 * $f['AnchorValue'];
        }));
        if (count($falls) < self::NO_COUNTER_FALLS) {
            return $findings;
        }
        return [array_merge($falls[0], [
            'Type'   => self::TYPE_NO_COUNTER,
            'Action' => CounterAnalyzer::ACTION_NONE,
            'Sure'   => false,
            'Count'  => count($falls)
        ])];
    }

    /**
     * Schlägt ein Messwert immer wieder verschieden hoch aus, gehört das zu ihm. Kehrt derselbe
     * Wert wieder (999,99), ist es eher ein Fehlerwert und bleibt stehen.
     */
    private function withoutNaturalSpikes(array $findings): array
    {
        $spikes = array_filter($findings, function ($f)
        {
            return $f['Type'] === GaugeAnalyzer::TYPE_GAUGE_SPIKE;
        });
        if (count(array_unique(array_column($spikes, 'FirstValue'))) < self::NATURAL_SPIKES) {
            return $findings;
        }
        return array_values(array_diff_key($findings, $spikes));
    }

    /**
     * Behält bei zu vielen Befunden die wichtigsten: eindeutige, dann reparierbare, dann Hinweise.
     */
    private function mostImportant(array $findings, int $limit, int &$hidden): array
    {
        if (count($findings) <= $limit) {
            return $findings;
        }
        $rank = function (array $f): int
        {
            return array_search($this->group($f), self::GROUPS, true);
        };
        usort($findings, function ($a, $b) use ($rank)
        {
            return $rank($a) <=> $rank($b);
        });
        $hidden += count($findings) - $limit;
        return array_slice($findings, 0, $limit);
    }

    /**
     * Alle geloggten Variablen mit Zahlenwerten. Eigene Angaben aus der Liste gehen vor.
     */
    private function automaticRows(int $archiveID, int $from): array
    {
        $own = [];
        foreach ($this->getVariables() as $row) {
            $own[$row['VariableID']] = $row;
        }
        $rows = [];
        foreach (AC_GetAggregationVariables($archiveID, false) as $entry) {
            $variableID = (int) $entry['VariableID'];
            if (isset($own[$variableID])) {
                if (!$own[$variableID]['Skip']) {
                    $rows[] = $own[$variableID];
                }
                continue;
            }
            if ($this->checkVariable($archiveID, $variableID) !== '' || (isset($entry['LastTime']) && $entry['LastTime'] > 0 && $entry['LastTime'] < $from)) {
                continue;
            }
            //Ganze Zahlen ohne Einheit sind meist Zustände oder Betriebsarten, keine Messwerte
            if ($entry['AggregationType'] != self::AGGREGATION_COUNTER && IPS_GetVariable($variableID)['VariableType'] == 1 && VariableUnit::read($variableID) === '') {
                continue;
            }
            $rows[] = $this->automaticRow($variableID);
        }
        return $rows;
    }

    private function automaticRow(int $variableID): array
    {
        return ['VariableID' => $variableID, 'MaxPower' => 0.0, 'MinValue' => 0.0, 'MaxValue' => 0.0, 'ReferenceID' => 0, 'Skip' => false, 'Auto' => true];
    }

    /**
     * Haken eines Befunds setzen (wird von der Liste beim Bearbeiten aufgerufen).
     */
    public function SetSelected(string $FindingID, bool $Selected)
    {
        $findings = $this->loadFindings();
        foreach ($findings as &$finding) {
            if ($finding['ID'] === $FindingID) {
                $finding['Repair'] = $Selected && $finding['Action'] !== CounterAnalyzer::ACTION_NONE;
            }
        }
        unset($finding);
        $this->storeFindings($findings);
    }

    /**
     * Wählt nur eindeutige Ausreißer (einzelne Werte) aus. Lücken und Versatz beruhen auf
     * Annahmen und werden bewusst einzeln oder über SelectGaps gewählt.
     */
    public function SelectAll(bool $Selected)
    {
        $this->select(function (array $finding) use ($Selected)
        {
            return $Selected && ($finding['Sure'] ?? false);
        });
    }

    /**
     * Wählt zusätzlich alle Lücken aus.
     */
    public function SelectGaps()
    {
        $this->select(function (array $finding)
        {
            return $finding['Repair'] || ($finding['Type'] === CounterAnalyzer::TYPE_GAP && $finding['Action'] !== CounterAnalyzer::ACTION_NONE);
        });
    }

    /**
     * Zeigt in der Liste nur eine Gruppe: all, sure (eindeutig), check (bitte prüfen),
     * totals (Stunden-/Tageswerte), note (nur Hinweis).
     * Haken bleiben auch bei ausgeblendeten Befunden gesetzt.
     */
    public function ShowOnly(string $Group)
    {
        $this->SetBuffer('Filter', in_array($Group, self::GROUPS, true) ? $Group : '');
        $this->updateFields($this->findingFields($this->loadFindings()));
    }

    /**
     * Zeigt die Werte rund um einen Befund als Kurve.
     *
     * @return string Bild als Data-URI, leer ohne Befund oder ohne Werte
     */
    public function ShowCurve(string $FindingID)
    {
        $archiveID = $this->getArchiveID();
        foreach ($this->loadFindings() as $finding) {
            if ($finding['ID'] !== $FindingID || $archiveID == 0 || $this->checkVariable($archiveID, (int) $finding['VariableID']) !== '') {
                continue;
            }
            if ($finding['Type'] === StoredTotals::TYPE) {
                $this->showTotals($finding);
                return '';
            }
            $gap = in_array($finding['Type'], [CounterAnalyzer::TYPE_GAP, GaugeAnalyzer::TYPE_GAUGE_GAP], true);
            //Bei wiederkehrenden Fehlerwerten die letzte Stelle, sie liegt am nächsten an heute
            $part = isset($finding['Parts']) ? $finding['Parts'][count($finding['Parts']) - 1] : $finding;
            $from = (int) $part['From'];
            $to = max($from, (int) $part['To']);
            $archive = new SymconArchive($archiveID);
            $variableID = (int) $finding['VariableID'];
            $inside = $archive->readAfter($variableID, $from - 1, $to, self::CURVE_INSIDE);
            $records = array_merge($archive->readBefore($variableID, $from, self::CURVE_AROUND), $inside);
            if (count($inside) < self::CURVE_INSIDE) {
                $records = array_merge($records, $archive->readAfter($variableID, $to, time(), self::CURVE_AROUND));
            }
            $planned = [];
            $plannedText = '';
            if ($finding['Action'] === CounterAnalyzer::ACTION_INTERPOLATE) {
                //Derselbe Plan wie bei "Reparieren", das Bild zeigt also genau das, was geschrieben würde
                $plan = $this->buildPlan([$finding]);
                $planned = $plan['blocks'][$variableID][0]['add'] ?? [];
                $plannedText = "\n" . (count($planned) > 0
                    ? sprintf($this->Translate('Green: %d planned values (%s), nothing has been written yet.'), count($planned), $plan['refNote'])
                    : implode("\n", $plan['skipped']));
            }
            $unit = VariableUnit::read($variableID);
            $flat = function (int $seconds, float $growth) use ($unit): array
            {
                return [$this->duration($seconds), rtrim(($growth > 0 ? '+' : '') . $this->number($growth) . ' ' . $unit)];
            };
            $svg = CurveImage::svg($records, $from, $to, $gap, function (float $value)
            {
                return $this->number($value);
            }, $planned, $finding['Type'] === CounterAnalyzer::TYPE_GAP ? $flat : null);
            if ($svg === '') {
                break;
            }
            $this->SetBuffer('CurveID', $FindingID);
            $row = $this->findingRows([$finding])[0];
            $counter = AC_GetAggregationType($archiveID, $variableID) == self::AGGREGATION_COUNTER;
            return $this->showCurvePopup($row['VariableID'] . "\n" . $row['TypeText'] . ', ' . date('d.m.Y H:i:s', $from) . "\n" . $row['Detail'] . $plannedText, $svg, true, !$counter && !isset($finding['Protected']));
        }
        $this->popup($this->Translate('There are no values for this finding any more. Please check again.'));
        return '';
    }

    /**
     * @param bool $finding Bild gehört zu einem Befund, er lässt sich dort als „kein Fehler“ markieren
     * @param bool $replace Werte aus anderen Variablen kommen in Frage
     *
     * @return string Bild als Data-URI
     */
    private function showCurvePopup(string $text, string $svg, bool $finding, bool $replace): string
    {
        $image = 'data:image/svg+xml;base64,' . base64_encode($svg);
        $this->updateFields([
            'CurveText'    => ['caption' => $text],
            'CurveImage'   => ['image' => $image],
            'CurveDismiss' => ['visible' => $finding],
            'CurveReplace' => ['visible' => $replace]
        ]);
        $this->UpdateFormField('CurvePopup', 'visible', false);
        $this->UpdateFormField('CurvePopup', 'visible', true);
        return $image;
    }

    /**
     * Trockenlauf: liest das Archiv, ändert nichts und sagt, was "Reparieren" tun würde.
     */
    public function Preview()
    {
        $plan = $this->buildPlan();
        $lines = $plan['lines'];
        if (count($lines) == 0) {
            $lines[] = $this->Translate('No finding selected.');
        } else {
            array_unshift($lines, $this->Translate('Preview, nothing was changed:'));
            $compacted = $this->compactedVariables(array_keys($plan['blocks']));
            if (count($compacted) > 0) {
                $lines[] = sprintf($this->Translate('⚠️ Compaction is configured in the archive for: %s.'), implode(', ', array_map(function ($variableID)
                {
                    return $this->variableName($variableID);
                }, $compacted)));
                $lines[] = $this->Translate('After the repair Symcon recalculates these variables and may merge values that are close together, also outside the repaired ones. "Undo" does not bring merged values back.');
            }
            $billing = array_values(array_intersect_key($this->billingVariables(), $plan['blocks']));
            if (count($billing) > 0) {
                $lines[] = $this->billingWarning($billing);
            }
        }
        $text = implode("\n", $lines);
        $this->popup($text);
        return $text;
    }

    /**
     * Repariert die ausgewählten Befunde. Originalwerte kommen vorher ins Journal.
     *
     * @param bool $Confirmed true = die Änderung ist gewollt. Das Formular fragt vorher nach, Skripte bestätigen damit selbst
     */
    public function Repair(bool $Confirmed)
    {
        if (!$Confirmed) {
            return $this->unconfirmed();
        }
        $plan = $this->buildPlan();
        if (count($plan['blocks']) == 0) {
            $text = implode("\n", array_merge([$this->Translate('Nothing to repair.')], $plan['skipped']));
            $this->popup($text);
            return $text;
        }

        $engine = $this->engine();
        $lines = [];
        $complete = count($plan['skipped']) == 0;
        foreach ($plan['blocks'] as $variableID => $blocks) {
            try {
                $entry = $engine->apply($variableID, $blocks, implode(', ', $plan['labels'][$variableID]));
                $line = sprintf($this->Translate('#%d: %d finding(s) repaired, %d values removed, %d written.'), $variableID, count($blocks), $entry['Removed'], $entry['Added']);
                if (!$entry['Reaggregated']) {
                    $line .= ' ' . $this->Translate('Reaggregation could not be started, please start it in the archive control.');
                }
                $lines[] = $line;
            } catch (\Throwable $e) {
                $complete = false;
                $lines[] = sprintf($this->Translate('#%d: ERROR – %s'), $variableID, $this->Translate($e->getMessage()));
            }
        }
        $lines = array_merge($lines, $plan['skipped']);
        $lines[] = $this->Translate('Reaggregation runs in the background (progress in the message window).');
        $lines = array_merge($lines, $this->balanceNote(), $this->journalNote());
        $this->LogMessage(implode(' | ', $lines), KL_NOTIFY);

        //Gleichen Zeitraum neu prüfen, damit die Liste zum Archiv passt
        $range = json_decode($this->GetBuffer('LastRange'), true);
        if (is_array($range)) {
            $remaining = $this->recheck(array_keys($plan['blocks']), (int) $range[0], (int) $range[1]);
            $lines[] = sprintf($this->Translate('After the repair: %d finding(s).'), $remaining);
        }
        $this->updateFields($this->journalFields());
        $text = implode("\n", $lines);
        $this->popup($text, $complete ? '✅' : '⚠️');
        return $text;
    }

    /**
     * Stellt die Originalwerte eines Journal-Eintrags wieder her.
     */
    public function Undo(string $JournalID, bool $Confirmed)
    {
        if (!$Confirmed) {
            return $this->unconfirmed();
        }
        if ($JournalID === '') {
            $text = $this->Translate('Please select an entry in the journal first.');
            $this->popup($text);
            return $text;
        }
        try {
            $entry = $this->engine()->undo($JournalID);
            $text = sprintf($this->Translate('#%d: Repair of %s undone. Reaggregation runs in the background.'), $entry['VariableID'], date('d.m.Y H:i:s', (int) $entry['Created']));
            $text = implode("\n", array_merge([$text], $this->balanceNote()));
            $icon = '✅';
            $this->recheckAfterUndo((int) $entry['VariableID']);
        } catch (\Throwable $e) {
            $text = sprintf($this->Translate('Undo not possible: %s'), $this->Translate($e->getMessage()));
            $icon = '⛔';
        }
        $this->LogMessage($text, KL_NOTIFY);
        $this->updateFields($this->journalFields());
        $this->popup($text, $icon);
        return $text;
    }

    /**
     * Kopfdaten der Journal-Einträge, neueste zuerst.
     */
    public function GetJournal()
    {
        return $this->journal()->listEntries();
    }

    /**
     * Liest für jeden ausgewählten Befund das Umfeld neu aus dem Archiv und plant den Eingriff.
     *
     * @return array ['blocks' => [VariableID => Blöcke], 'labels' => [...], 'lines' => Vorschautext, 'skipped' => Hinweise]
     */
    private function buildPlan(?array $findings = null): array
    {
        $result = ['blocks' => [], 'labels' => [], 'lines' => [], 'skipped' => [], 'refNote' => ''];
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0) {
            $result['skipped'][] = $this->Translate('No archive instance found.');
            return $result;
        }
        $archive = new SymconArchive($archiveID);
        $config = [];
        foreach ($this->getVariables() as $row) {
            $config[$row['VariableID']] = $row;
        }

        //Ohne Angabe alles, was angehakt ist
        $selected = array_filter($findings ?? $this->loadFindings(), function ($finding) use ($findings)
        {
            return ($findings !== null || $finding['Repair']) && $this->isRepairable($finding);
        });
        usort($selected, function ($a, $b)
        {
            return [$a['VariableID'], $a['From']] <=> [$b['VariableID'], $b['From']];
        });

        $lastTo = [];
        foreach ($selected as $finding) {
            $variableID = (int) $finding['VariableID'];
            $name = $this->variableName($variableID) . ' ' . $this->Translate(self::TYPE_TEXT[$finding['Type']]) . ' ' . date('d.m.Y H:i:s', (int) $finding['From']);
            if ((!isset($config[$variableID]) && !$this->ReadPropertyBoolean('AutoAll') && $finding['Type'] !== FollowError::TYPE) || $this->checkVariable($archiveID, $variableID) !== '') {
                $result['skipped'][] = $name . ': ' . $this->Translate('skipped, the variable cannot be checked (any more).');
                continue;
            }

            //Auch hier, falls sich seit der Prüfung etwas geändert hat
            $reason = ProtectedVariable::reason($variableID, AC_GetAggregationType($archiveID, $variableID) == self::AGGREGATION_COUNTER);
            if ($reason !== '') {
                $result['skipped'][] = $name . ': ' . $this->Translate(ProtectedVariable::REASONS[$reason]);
                continue;
            }

            if (isset($finding['Parts'])) {
                $this->planParts($archive, $finding, $name, $result, $lastTo);
                continue;
            }

            $planner = new RepairPlanner();
            $planner->step = max(10, $this->ReadPropertyInteger('InterpolationStep'));
            $planner->integer = IPS_GetVariable($variableID)['VariableType'] == 1;

            $ctx = $archive->read($variableID, (int) $finding['CtxFrom'], (int) $finding['CtxTo']);
            $ref = [];
            $refNote = '';
            if ($finding['Action'] === CounterAnalyzer::ACTION_INTERPOLATE) {
                $referenceID = $config[$variableID]['ReferenceID'] ?? 0;
                if ($referenceID > 0 && IPS_VariableExists($referenceID)) {
                    $ref = $archive->read($referenceID, (int) $finding['CtxFrom'] - 3600, (int) $finding['CtxTo'] + 3600);
                    $refNote = count($ref) >= 2 ? sprintf($this->Translate('following #%d'), $referenceID) : sprintf($this->Translate('linear, reference #%d has no values there'), $referenceID);
                } else {
                    $refNote = $this->Translate('linear');
                }
            }
            $block = $planner->plan($finding, $ctx, $ref);
            if ($block === null) {
                $result['skipped'][] = $name . ': ' . ($planner->reason === RepairPlanner::REASON_NO_POINTS
                    ? $this->Translate('skipped, the resolution of the counter leaves no room for values in between.')
                    : $this->Translate('skipped, the archive has changed since the analysis. Please analyze again.'));
                continue;
            }
            if ($block['from'] <= ($lastTo[$variableID] ?? 0)) {
                $result['skipped'][] = $name . ': ' . $this->Translate('skipped, overlaps with another finding. Please analyze again afterwards.');
                continue;
            }
            $lastTo[$variableID] = $block['to'];

            $result['refNote'] = $refNote;
            $result['blocks'][$variableID][] = $block;
            $result['labels'][$variableID][] = $this->Translate(self::TYPE_TEXT[$finding['Type']]) . ' ' . date('d.m. H:i', (int) $finding['From']);
            switch ($finding['Action']) {
                case CounterAnalyzer::ACTION_DELETE:
                    $result['lines'][] = $name . ': ' . sprintf($this->Translate('delete %d value(s).'), $finding['Count']) . $this->keptText(count($block['add']));
                    break;
                case CounterAnalyzer::ACTION_SHIFT:
                    $result['lines'][] = $name . ': ' . sprintf($this->Translate('shift %d values by %s (until %s).'), count($block['add']), $this->number((float) $finding['Offset']), date('d.m.Y H:i:s', (int) $finding['To']));
                    break;
                case CounterAnalyzer::ACTION_INTERPOLATE:
                    $result['lines'][] = $name . ': ' . sprintf($this->Translate('insert %d values (%s), from %s to %s until %s.'), count($block['add']), $refNote, $this->number((float) $finding['AnchorValue']), $this->number((float) $finding['ReturnValue']), date('d.m.Y H:i:s', (int) $finding['ReturnTS']));
                    break;
            }
        }
        $result['lines'] = array_merge($result['lines'], $result['skipped']);
        return $result;
    }

    /**
     * Plant alle Stellen eines wiederkehrenden Fehlerwerts, jede wird einzeln mit dem Archiv verglichen.
     */
    private function planParts(SymconArchive $archive, array $finding, string $name, array &$result, array &$lastTo): void
    {
        $variableID = (int) $finding['VariableID'];
        $planner = new RepairPlanner();
        $planned = 0;
        $kept = 0;
        foreach ($finding['Parts'] as $part) {
            $block = $planner->plan($part, $archive->read($variableID, (int) $part['CtxFrom'], (int) $part['CtxTo']));
            if ($block === null || $block['from'] <= ($lastTo[$variableID] ?? 0)) {
                continue;
            }
            $lastTo[$variableID] = $block['to'];
            $result['blocks'][$variableID][] = $block;
            $planned++;
            $kept += count($block['add']);
        }
        if ($planned > 0) {
            $result['labels'][$variableID][] = $this->Translate(self::TYPE_TEXT[$finding['Type']]) . ' ' . $this->number((float) $finding['FirstValue']);
            $result['lines'][] = $name . ': ' . sprintf($this->Translate('delete %d value(s).'), $planned) . $this->keptText($kept);
        }
        if ($planned < $finding['Count']) {
            $result['skipped'][] = $name . ': ' . sprintf($this->Translate('%d value(s) skipped, the archive has changed since the analysis or another finding overlaps.'), $finding['Count'] - $planned);
        }
    }

    private function keptText(int $count): string
    {
        return $count > 0 ? ' ' . sprintf($this->Translate('%d other value(s) from the same second stay.'), $count) : '';
    }

    /**
     * Nach „Rückgängig“ zählt für diese Variable wieder, was vorher im Archiv stand. Alle anderen Befunde bleiben stehen.
     */
    private function recheckAfterUndo(int $variableID): void
    {
        if ($this->GetBuffer('Check') !== '') {
            return;
        }
        $range = json_decode($this->GetBuffer('LastRange'), true);
        if (is_array($range)) {
            $this->recheck([$variableID], (int) $range[0], (int) $range[1]);
            return;
        }
        $this->storeFindings(array_values(array_filter($this->loadFindings(), function ($finding) use ($variableID)
        {
            return $finding['VariableID'] != $variableID;
        })));
    }

    /**
     * Prüft nur die reparierten Variablen neu, die übrigen Befunde bleiben stehen.
     */
    private function recheck(array $variableIDs, int $from, int $to): int
    {
        $config = [];
        foreach ($this->getVariables() as $row) {
            $config[$row['VariableID']] = $row;
        }
        $findings = array_filter($this->loadFindings(), function ($finding) use ($variableIDs)
        {
            return !in_array($finding['VariableID'], $variableIDs);
        });
        foreach ($variableIDs as $variableID) {
            $result = $this->checkRow($this->getArchiveID(), $config[$variableID] ?? $this->automaticRow($variableID), $from, $to, function ()
            {
            }, false);
            $findings = array_merge($findings, $this->guard($result['findings']));
        }
        $findings = array_values($findings);
        $this->storeFindings($findings);
        return count($findings);
    }

    private function showStatus(string $text): void
    {
        $this->SetBuffer('Status', $text);
        if ($this->GetBuffer('Check') === '') {
            $this->saveFindings();
        }
        $this->UpdateFormField('CheckStatus', 'caption', $text);
    }

    private function select(callable $choose): void
    {
        $findings = $this->loadFindings();
        foreach ($findings as &$finding) {
            $finding['Repair'] = $finding['Action'] !== CounterAnalyzer::ACTION_NONE && $choose($finding);
        }
        unset($finding);
        $this->storeFindings($findings);
    }

    private function engine(): RepairEngine
    {
        return new RepairEngine(
            new SymconArchive($this->getArchiveID()),
            $this->journal(),
            null,
            function (string $text)
            {
                return $this->Translate($text);
            }
        );
    }

    /**
     * Schwellen in die Einheit der Variable umrechnen.
     */
    private function analyzerConfig(array $row, int $maxFindings): AnalyzerConfig
    {
        //Energie: kWh je Einheit der Variable. Alles andere wird in der eigenen Einheit gerechnet
        $factor = VariableUnit::energyFactor(VariableUnit::read($row['VariableID'])) ?? 1.0;
        $config = new AnalyzerConfig();
        $config->maxRate = $row['MaxPower'] > 0 ? $row['MaxPower'] / 3600 / $factor : 0.0;
        $config->tolerance = max(0.0, $this->ReadPropertyFloat('Tolerance')) / $factor;
        $config->maxGap = max(60, $this->ReadPropertyInteger('MaxGap'));
        $config->gapMinDelta = max(0.0, $this->ReadPropertyFloat('GapMinEnergy')) / $factor;
        $config->maxExcursionSeconds = max(1, $this->ReadPropertyInteger('MaxExcursionHours')) * 3600;
        $config->maxExcursionRecords = self::MAX_SHIFT_RECORDS;
        $config->maxFindings = max(0, $maxFindings);
        return $config;
    }

    /**
     * @return string Leer, wenn die Variable geprüft werden kann, sonst der Grund
     */
    private function checkVariable(int $archiveID, int $variableID): string
    {
        if (!IPS_VariableExists($variableID)) {
            return $this->Translate('Variable does not exist.');
        }
        $type = IPS_GetVariable($variableID)['VariableType'];
        if ($type != 1 && $type != 2) {
            return $this->Translate('Variable is neither integer nor float.');
        }
        if (!AC_GetLoggingStatus($archiveID, $variableID)) {
            return $this->Translate('Logging is not active.');
        }
        return '';
    }

    /**
     * Erlaubter Bereich eines Messwerts. Beide 0 = kein Bereich eingetragen.
     *
     * @return array|null [kleinster, größter], null bei vertauschten Grenzen
     */
    private function valueRange(array $row): ?array
    {
        if ($row['MinValue'] == 0 && $row['MaxValue'] == 0) {
            return [null, null];
        }
        return $row['MinValue'] < $row['MaxValue'] ? [$row['MinValue'], $row['MaxValue']] : null;
    }

    private function getVariables(): array
    {
        $rows = json_decode($this->ReadPropertyString('Variables'), true);
        $variables = [];
        if (!is_array($rows)) {
            return $variables;
        }
        foreach ($rows as $row) {
            $variableID = (int) ($row['VariableID'] ?? 0);
            if ($variableID <= 0 || isset($variables[$variableID])) {
                continue;
            }
            $variables[$variableID] = [
                'VariableID'  => $variableID,
                'MaxPower'    => (float) ($row['MaxPower'] ?? 0),
                'MinValue'    => (float) ($row['MinValue'] ?? 0),
                'MaxValue'    => (float) ($row['MaxValue'] ?? 0),
                'ReferenceID' => (int) ($row['ReferenceID'] ?? 0),
                'Skip'        => (bool) ($row['Skip'] ?? false)
            ];
        }
        return array_values($variables);
    }

    /**
     * Gespeicherte Zeilen für das Formular, ergänzt um Art und Einheit aus Archiv und Variable (nur Anzeige).
     */
    private function variableRows(): array
    {
        $rows = json_decode($this->ReadPropertyString('Variables'), true);
        $result = [];
        $archiveID = $this->getArchiveID();
        foreach (is_array($rows) ? $rows : [] as $row) {
            $variableID = (int) ($row['VariableID'] ?? 0);
            $text = '';
            if ($variableID > 0 && IPS_VariableExists($variableID)) {
                $unit = VariableUnit::read($variableID);
                if ($archiveID == 0 || !AC_GetLoggingStatus($archiveID, $variableID)) {
                    $text = $this->Translate('not logged');
                } elseif (AC_GetAggregationType($archiveID, $variableID) != self::AGGREGATION_COUNTER) {
                    $text = $unit === '' ? $this->Translate('Measured value') : sprintf($this->Translate('Measured value: %s'), $unit);
                } elseif ($unit === '') {
                    $text = $this->Translate('Counter without unit, max. per hour');
                } elseif (VariableUnit::energyFactor($unit) !== null) {
                    $text = sprintf($this->Translate('Counter: %s, max. in kW'), $unit);
                } else {
                    $text = sprintf($this->Translate('Counter: %s, max. in %s/h'), $unit, $unit);
                }
            }
            $result[] = [
                'VariableID'  => $variableID,
                'MaxPower'    => (float) ($row['MaxPower'] ?? 0),
                'MinValue'    => (float) ($row['MinValue'] ?? 0),
                'MaxValue'    => (float) ($row['MaxValue'] ?? 0),
                'UnitText'    => $text,
                'ReferenceID' => (int) ($row['ReferenceID'] ?? 0),
                'Skip'        => (bool) ($row['Skip'] ?? false)
            ];
        }
        return $result;
    }

    /**
     * Zeilen, die getVariables() übergeht: ohne Variable oder doppelt (es gilt die erste Zeile).
     *
     * @return array Hinweistexte
     */
    private function ignoredRows(): array
    {
        $rows = json_decode($this->ReadPropertyString('Variables'), true);
        $notes = [];
        $seen = [];
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            $variableID = (int) ($row['VariableID'] ?? 0);
            if ($variableID <= 0) {
                $notes[] = sprintf($this->Translate('Row %d: No variable selected, the row is ignored.'), $index + 1);
            } elseif (isset($seen[$variableID])) {
                $notes[] = sprintf($this->Translate('Row %d: #%d is already entered in row %d, the settings there apply.'), $index + 1, $variableID, $seen[$variableID]);
            } else {
                $seen[$variableID] = $index + 1;
            }
        }
        return $notes;
    }

    private function validateConfiguration(): int
    {
        if ($this->getArchiveID() == 0) {
            return self::STATUS_NO_ARCHIVE;
        }
        $from = $this->parseDate($this->ReadPropertyString('StartDate'), false);
        $to = $this->parseDate($this->ReadPropertyString('EndDate'), true);
        if ($from !== null && $to !== null && $from > $to) {
            return self::STATUS_DATE_RANGE;
        }
        if (!$this->ReadPropertyBoolean('AutoAll') && count($this->getVariables()) == 0) {
            return self::STATUS_INACTIVE;
        }
        return self::STATUS_ACTIVE;
    }

    private function getArchiveID(): int
    {
        $ids = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($ids) > 0 ? $ids[0] : 0;
    }

    private function loadFindings(): array
    {
        $findings = json_decode($this->GetBuffer('Findings'), true);
        return is_array($findings) ? $findings : [];
    }

    private function storeFindings(array $findings): void
    {
        $this->SetBuffer('Findings', json_encode($findings));
        $this->saveFindings();
        $this->updateFields($this->findingFields($findings));
    }

    private function group(array $finding): string
    {
        if ($finding['Action'] === CounterAnalyzer::ACTION_NONE) {
            return 'note';
        }
        if ($finding['Action'] === StoredTotals::TYPE) {
            return 'totals';
        }
        return ($finding['Sure'] ?? false) ? 'sure' : 'check';
    }

    /**
     * Lässt sich der Befund an den Einzelwerten beheben (nicht nur ein Hinweis, nicht neu berechnen)?
     */
    private function isRepairable(array $finding): bool
    {
        return !in_array($finding['Action'], [CounterAnalyzer::ACTION_NONE, StoredTotals::TYPE], true);
    }

    /**
     * Heikle Variablen: Schalter, Vorgaben und Batterieanzeigen werden zum Hinweis, bei Variablen einer
     * Ladestromabrechnung merkt sich der Befund deren Namen für die Rückfrage.
     */
    private function guard(array $findings): array
    {
        $archiveID = $this->getArchiveID();
        $billing = $this->billingVariables();
        foreach ($findings as &$finding) {
            $variableID = (int) $finding['VariableID'];
            if (!IPS_VariableExists($variableID)) {
                continue;
            }
            $reason = ProtectedVariable::reason($variableID, AC_GetAggregationType($archiveID, $variableID) == self::AGGREGATION_COUNTER);
            if ($reason !== '') {
                $finding['Protected'] = $reason;
                $finding['Action'] = CounterAnalyzer::ACTION_NONE;
                $finding['Sure'] = false;
                $finding['Repair'] = false;
            }
            if (isset($billing[$variableID])) {
                $finding['Billing'] = $billing[$variableID];
            }
        }
        unset($finding);
        return $findings;
    }

    /**
     * Variablen, mit denen eine Ladestromabrechnung rechnet. Fragt andere Instanzen ab, deshalb nur auf
     * Klick oder im Hintergrund aufrufen, nie beim Laden des Formulars.
     *
     * @return array [Variable => Name der Abrechnung]
     */
    private function billingVariables(): array
    {
        $found = [];
        foreach (IPS_GetInstanceListByModuleID(self::BILLING_GUID) as $instanceID) {
            $name = IPS_GetName($instanceID);
            $collect = function ($value) use (&$collect, &$found, $name): void
            {
                if (is_string($value) && in_array($value[0] ?? '', ['[', '{'], true)) {
                    $value = json_decode($value, true);
                }
                if (is_array($value)) {
                    array_walk($value, $collect);
                } elseif (is_int($value) && $value >= self::FIRST_ID && IPS_VariableExists($value)) {
                    $found[$value] = $name;
                }
            };
            $collect((string) IPS_GetConfiguration($instanceID));
        }
        return $found;
    }

    private function billingWarning(array $names): string
    {
        return sprintf($this->Translate('⚠️ The charging bill "%s" uses these values. Months that are already billed can change afterwards.'), implode('", "', array_unique($names)));
    }

    /**
     * Variablen mit eingestellter Verdichtung. Die Neuaggregation nach einer Reparatur kann sie auslösen.
     */
    private function compactedVariables(array $variableIDs): array
    {
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0 || !function_exists('AC_GetCompaction')) {
            return [];
        }
        return array_values(array_filter(array_unique($variableIDs), function ($variableID) use ($archiveID)
        {
            return $this->checkVariable($archiveID, $variableID) === '' && count(AC_GetCompaction($archiveID, $variableID)) > 0;
        }));
    }

    /**
     * Sicherheitsabfrage vor „Rückgängig“. Welcher Eintrag markiert ist, weiß erst die Konsole, deshalb gilt der Hinweis allgemein.
     */
    private function undoQuestion(): string
    {
        $question = $this->Translate('The original values of this entry will be restored. Continue?');
        if (count($this->compactedVariables(array_map('intval', array_column($this->journal()->listEntries(), 'VariableID')))) == 0) {
            return $question;
        }
        return $this->Translate('⚠️ Compaction is set in the archive for at least one variable in the journal. Values that Symcon merged there after the repair do not come back.') . ' ' . $question;
    }

    /**
     * Sicherheitsabfrage vor der Reparatur, mit Warnung bei eingestellter Verdichtung.
     */
    private function repairQuestion(array $findings): string
    {
        $findings = array_filter($findings, function ($finding)
        {
            return $finding['Repair'] && $this->isRepairable($finding);
        });
        $compacted = count($this->compactedVariables(array_column($findings, 'VariableID')));
        $billing = array_column($findings, 'Billing');
        $question = (count($billing) > 0 ? $this->billingWarning($billing) . ' ' : '') . $this->Translate('The selected findings will be repaired in the archive. The original values go into the journal and can be restored from there. Continue?');
        if ($compacted == 0) {
            return $question;
        }
        return sprintf($this->Translate('⚠️ Selected variables with compaction in the archive: %d. After the repair Symcon may merge further values there, "Undo" does not bring those back.'), $compacted) . ' ' . $question;
    }

    /**
     * Alles, was im Formular von den Befunden abhängt: Liste, Filterknöpfe, Auswahlknöpfe.
     * Knöpfe sind nur zu sehen, wenn sie etwas bewirken.
     */
    private function findingFields(array $findings): array
    {
        $groups = array_fill_keys(self::GROUPS, []);
        $selected = 0;
        $gaps = 0;
        $recompute = [];
        foreach ($findings as $finding) {
            $groups[$this->group($finding)][] = $finding;
            $selected += $finding['Repair'] ? 1 : 0;
            $gaps += $finding['Type'] === CounterAnalyzer::TYPE_GAP && $this->isRepairable($finding) ? 1 : 0;
            if ($finding['Repair'] && $finding['Action'] === StoredTotals::TYPE) {
                $recompute[] = $finding;
            }
        }
        $repair = $selected - count($recompute);
        $filter = $this->GetBuffer('Filter');
        if (count($groups[$filter] ?? []) == 0) {
            $filter = '';
        }
        $shown = $filter === '' ? array_merge(...array_values($groups)) : $groups[$filter];
        $mixed = count(array_filter($groups)) > 1;
        $button = function (string $text, int $count, string $group) use ($filter, $mixed): array
        {
            return ['caption' => ($filter === $group ? '▶ ' : '') . $text . ' (' . $count . ')', 'visible' => $count > 0 && $mixed];
        };
        $hidden = $selected - count(array_filter($shown, function ($finding)
        {
            return $finding['Repair'];
        }));
        if ($selected == 0) {
            $hint = count($findings) > count($groups['note'])
                ? $this->Translate('Tick what you want to repair or what is no error. Nothing is changed before that.')
                : $this->Translate('These are notes only, there is nothing to repair here. If one is no error, mark it via "show".');
        } else {
            $hint = $hidden > 0
                ? sprintf($this->Translate('%d selected, %d of them not visible at the moment because of the filter.'), $selected, $hidden)
                : sprintf($this->Translate('%d selected.'), $selected);
        }
        return [
            'FilterAll'      => $button($this->Translate('All'), count($findings), ''),
            'FilterSure'     => $button('🟢 ' . $this->Translate('Clear errors'), count($groups['sure']), 'sure'),
            'FilterCheck'    => $button('🟡 ' . $this->Translate('Please check'), count($groups['check']), 'check'),
            'FilterTotals'   => $button('🔵 ' . $this->Translate('Hour and day values'), count($groups['totals']), 'totals'),
            'FilterNote'     => $button('⚪ ' . $this->Translate('Notes only'), count($groups['note']), 'note'),
            'Findings'       => ['values' => $this->findingRows($shown), 'rowCount' => $this->rowCount(count($shown), self::MAX_ROWS), 'visible' => count($shown) > 0],
            'SelectionHint'  => ['caption' => $hint, 'visible' => count($findings) > 0],
            'SelectSure'     => ['visible' => count($groups['sure']) > 0],
            'SelectGaps'     => ['visible' => $gaps > 0],
            'SelectTotals'   => ['visible' => count($groups['totals']) > 0],
            'ClearSelection' => ['visible' => $selected > 0],
            'DismissButton'  => ['caption' => $this->Translate('No error') . ' (' . $selected . ')', 'visible' => $selected > 0],
            'PreviewButton'  => ['visible' => $repair > 0],
            'RepairButton'   => ['caption' => $this->Translate('Repair selected') . ' (' . $repair . ')', 'visible' => $repair > 0, 'confirm' => $this->repairQuestion($findings)],
            'RecomputeButton' => ['caption' => $this->Translate('Recalculate hour and day values') . ' (' . count($recompute) . ')', 'visible' => count($recompute) > 0, 'confirm' => count($recompute) > 0 ? $this->recomputeQuestion($recompute) : '']
        ];
    }

    private function journalFields(): array
    {
        $rows = $this->journalRows();
        $caption = $this->Translate('Journal');
        if (count($rows) > 0) {
            $caption = '🧾  ' . sprintf($this->Translate('Journal: %d entries, last one %s'), count($rows), $rows[0]['Date']);
        }
        return $this->surplusFields() + [
            'JournalPanel' => ['caption' => $caption, 'visible' => count($rows) > 0 && !$this->layoutHidden('JournalPanel')],
            'UndoButton'   => ['confirm' => $this->undoQuestion()],
            'Journal'      => ['values' => $rows, 'rowCount' => $this->rowCount(count($rows), self::MAX_JOURNAL_ROWS)]
        ];
    }

    private function runningFields(bool $running): array
    {
        return [
            'CheckNow'   => ['visible' => !$running],
            'CheckRange' => ['visible' => !$running],
            'StopCheck'  => ['visible' => $running]
        ];
    }

    /**
     * So hoch wie nötig. 0 hieße in Symcon: den ganzen restlichen Platz füllen.
     */
    private function rowCount(int $rows, int $most): int
    {
        return max(1, min($most, $rows));
    }

    private function findingRows(array $findings): array
    {
        $rows = [];
        foreach ($findings as $f) {
            $repairable = $f['Action'] !== CounterAnalyzer::ACTION_NONE;
            switch ($f['Type']) {
                case CounterAnalyzer::TYPE_GAP:
                    $detail = sprintf($this->Translate('%s without values, increase %s (%s → %s)'), $this->duration($f['ReturnTS'] - $f['AnchorTS']), $this->number($f['ReturnValue'] - $f['AnchorValue']), $this->number($f['AnchorValue']), $this->number($f['ReturnValue']));
                    $action = $this->Translate('insert values');
                    break;
                case GaugeAnalyzer::TYPE_RANGE:
                    $detail = sprintf($this->Translate('%d value(s) from %s to %s, until %s'), $f['Count'], $this->number($f['Lowest']), $this->number($f['Highest']), date('d.m.Y H:i:s', (int) $f['To']));
                    $action = $repairable ? sprintf($this->Translate('delete %d value(s).'), $f['Count']) : $this->Translate('note only, please check yourself');
                    break;
                case GaugeAnalyzer::TYPE_GAUGE_SPIKE:
                    $detail = $this->number($f['AnchorValue']) . ' → ' . $this->number($f['FirstValue']) . ' → ' . $this->number($f['ReturnValue']);
                    $action = $this->Translate('delete value, but it may be real');
                    break;
                case RepeatedError::TYPE:
                    $detail = sprintf($this->Translate('%s occurs %d times, until %s, e.g. %s → %s → %s'), $this->number($f['FirstValue']), $f['Total'], date('d.m.Y H:i:s', (int) $f['To']), $this->number($f['AnchorValue']), $this->number($f['FirstValue']), $this->number($f['ReturnValue']));
                    $action = sprintf($this->Translate('delete %d value(s), but they may be real'), $f['Count']);
                    break;
                case GaugeAnalyzer::TYPE_GAUGE_GAP:
                    $detail = sprintf($this->Translate('%s without values (%s → %s)'), $this->duration($f['ReturnTS'] - $f['AnchorTS']), $this->number($f['AnchorValue']), $this->number($f['ReturnValue']));
                    $action = $this->Translate('note only, please check yourself');
                    break;
                case CounterAnalyzer::TYPE_SPIKE:
                    $detail = $this->number($f['AnchorValue']) . ' → ' . $this->number($f['FirstValue']) . ' → ' . $this->number($f['ReturnValue']);
                    $action = $this->Translate('delete value');
                    break;
                case CounterAnalyzer::TYPE_GARBAGE:
                    $detail = sprintf($this->Translate('%d implausible values until %s, before %s, after %s'), $f['Count'], date('d.m.Y H:i:s', (int) $f['To']), $this->number($f['AnchorValue']), $this->number($f['ReturnValue']));
                    $action = $this->Translate('note only, please check yourself');
                    break;
                case CounterAnalyzer::TYPE_SHIFT:
                    $detail = sprintf($this->Translate('%d values on a wrong level until %s (%s → %s)'), $f['Count'], date('d.m.Y H:i:s', (int) $f['To']), $this->number($f['AnchorValue']), $this->number($f['FirstValue']));
                    $action = $repairable ? sprintf($this->Translate('shift by %s'), $this->number($f['Offset'])) : $this->Translate('too many values for a shift');
                    break;
                case FollowError::TYPE:
                    $detail = sprintf($this->Translate('taken over from %s: %s → %s'), $this->variableName((int) $f['SourceID']), $this->number($f['AnchorValue']), $this->number($f['FirstValue']));
                    if ($f['Action'] === CounterAnalyzer::ACTION_DELETE) {
                        $action = $this->Translate('delete value');
                    } elseif ($repairable) {
                        $action = sprintf($this->Translate('shift by %s'), $this->number($f['Offset']));
                    } else {
                        $action = $f['ReturnTS'] == 0 ? $this->Translate('still wrong today, correct the counter first') : $this->Translate('too many values for a shift');
                    }
                    break;
                case StoredTotals::TYPE:
                    $detail = $this->totalsDetail($f);
                    $action = $this->Translate('recalculate, single values stay');
                    break;
                case self::TYPE_NO_COUNTER:
                    $detail = sprintf($this->Translate('fell %d times, e.g. %s → %s'), $f['Count'], $this->number($f['AnchorValue']), $this->number($f['FirstValue']));
                    $action = $this->Translate('check logging type "Counter"');
                    break;
                default:
                    $detail = sprintf($this->Translate('%s → %s, continues on the new level'), $this->number($f['AnchorValue']), $this->number($f['FirstValue']));
                    $action = $this->Translate('no automatic repair');
            }
            if (isset($f['Protected'])) {
                $action = $this->Translate(ProtectedVariable::REASONS[$f['Protected']]);
            }
            if (isset($f['Billing'])) {
                $detail .= ' · 🧾 ' . $f['Billing'];
            }
            $rows[] = [
                'ID'         => $f['ID'],
                'Repair'     => (bool) $f['Repair'],
                'VariableID' => $this->variableName((int) $f['VariableID']),
                'TypeText'   => $this->Translate(self::TYPE_TEXT[$f['Type']]),
                'Date'       => date('d.m.Y H:i:s', (int) $f['From']),
                'Detail'     => $detail,
                'ActionText' => $action,
                'Curve'      => $this->Translate('show'),
                'editable'   => $repairable,
                'rowColor'   => self::GROUP_COLOR[$this->group($f)]
            ];
        }
        return $rows;
    }

    private function journalRows(): array
    {
        $rows = [];
        foreach ($this->GetJournal() as $entry) {
            //Lange Aufzählungen kürzen, die Einzelheiten stehen im Journal-Dokument
            $parts = explode(', ', $entry['Label']);
            $label = $parts[0] . (count($parts) > 1 ? ' ' . sprintf($this->Translate('and %d more'), count($parts) - 1) : '');
            $rows[] = [
                'ID'         => $entry['ID'],
                'Date'       => date('d.m.Y H:i:s', (int) $entry['Created']),
                'VariableID' => $this->variableName((int) $entry['VariableID']),
                'StateText'  => $this->Translate(self::STATE_TEXT[$entry['State']] ?? $entry['State']),
                'Removed'    => $entry['Removed'],
                'Added'      => $entry['Added'],
                'Label'      => $label,
                'rowColor'   => self::STATE_COLOR[$entry['State']] ?? ''
            ];
        }
        return $rows;
    }

    /**
     * SelectDate-Wert ({"year":..,"month":..,"day":..}) in einen Zeitstempel wandeln.
     */
    private function parseDate(string $json, bool $endOfDay): ?int
    {
        $value = json_decode($json, true);
        if (!is_array($value) || !isset($value['year'], $value['month'], $value['day'])) {
            return null;
        }
        if (!checkdate((int) $value['month'], (int) $value['day'], (int) $value['year'])) {
            return null;
        }
        if ($endOfDay) {
            return mktime(23, 59, 59, (int) $value['month'], (int) $value['day'], (int) $value['year']);
        }
        return mktime(0, 0, 0, (int) $value['month'], (int) $value['day'], (int) $value['year']);
    }

    /**
     * Name mit übergeordnetem Objekt, viele Variablen heißen nur "Value" oder "Leistung".
     */
    private function variableName(int $variableID): string
    {
        if (!IPS_VariableExists($variableID)) {
            return '#' . $variableID;
        }
        $parentID = IPS_GetParent($variableID);
        return IPS_GetName($variableID) . ($parentID > 0 ? ' (' . IPS_GetName($parentID) . ')' : '') . ' #' . $variableID;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, ',', '.'), '0'), ',');
    }

    private function duration(int $seconds): string
    {
        if ($seconds >= 2 * self::DAY) {
            return sprintf($this->Translate('%s days'), $this->number(round($seconds / self::DAY, 1)));
        }
        if ($seconds >= 7200) {
            return $this->number(round($seconds / 3600, 1)) . ' h';
        }
        return (int) round($seconds / 60) . ' min';
    }

    /**
     * Aufwand je Variable. Er hängt an der Zahl der Werte im Zeitraum, die von Variable zu Variable
     * um das Tausendfache schwankt. Symcon nennt nur die Gesamtzahl, sie wird auf den Zeitraum umgelegt.
     */
    private function weights(int $archiveID, array $rows, int $from, int $to): array
    {
        $records = [];
        foreach (AC_GetAggregationVariables($archiveID, false) as $entry) {
            $first = (int) ($entry['FirstTime'] ?? 0);
            $last = (int) ($entry['LastTime'] ?? 0);
            $share = max(0, min($to, $last) - max($from, $first)) / max(1, $last - $first);
            $records[(int) $entry['VariableID']] = (int) round(($entry['RecordCount'] ?? 0) * min(1, $share));
        }
        return array_map(function ($row) use ($records)
        {
            return self::BASE_WEIGHT + ($records[(int) $row['VariableID']] ?? 0);
        }, $rows);
    }

    /**
     * @param float $part Anteil der Variable, die gerade geprüft wird
     *
     * @return array [Prozent, Text mit Restzeit]
     */
    private function progressState(array $check, float $part = 0.0): array
    {
        if (isset($check['counters'])) {
            return [99, '99 % · ' . $this->Translate('almost done')];
        }
        $position = $check['position'];
        $done = array_sum(array_slice($check['weights'], 0, $position)) + $part * ($check['weights'][$position] ?? 0);
        $share = $done / max(1, array_sum($check['weights']));
        $percent = min(99, (int) floor($share * 100));
        $elapsed = time() - $check['started'];
        if ($share < self::ETA_MIN_SHARE || $elapsed < self::ETA_MIN_SECONDS) {
            return [$percent, $percent . ' % · ' . $this->Translate('The time left is being calculated ...')];
        }
        $left = $elapsed * (1 - $share) / $share;
        return [$percent, $percent . ' % · ' . ($left < 60
            ? $this->Translate('less than 1 min left')
            : sprintf($this->Translate('about %s left'), $this->duration((int) (ceil($left / 60) * 60))))];
    }

    /**
     * @param float $worked Dauer des letzten Abschnitts in Sekunden
     *
     * @return int Pause bis zum nächsten in Millisekunden
     */
    private static function pause(float $worked): int
    {
        return (int) min(self::MAX_PAUSE_MS, max(self::PAUSE_MS, $worked * 1000));
    }

    private function showProgress(array $check, float $part = 0.0): void
    {
        [$percent, $text] = $this->progressState($check, $part);
        $this->progress($percent, true, $text);
    }

    private function progress(int $percent, bool $visible, string $text = ''): void
    {
        $this->UpdateFormField('ProgressText', 'caption', $text);
        $this->UpdateFormField('ProgressText', 'visible', $visible);
        $this->UpdateFormField('Progress', 'current', $percent);
        $this->UpdateFormField('Progress', 'visible', $visible);
        if (!$visible) {
            $this->updateFields($this->runningFields(false));
        }
    }

    /**
     * Ein EMS speichert seine Tagesbilanz und rechnet sie nach einer Reparatur nicht von selbst neu.
     */
    private function balanceNote(): array
    {
        if (count(IPS_GetInstanceListByModuleID(self::EMS_GUID)) == 0) {
            return [];
        }
        return [$this->Translate('ℹ️ Your energy management (EMS) stores its daily balance. If it uses this variable, click "🔄 Recalculate the last 30 days" there.')];
    }

    /**
     * Gleich nach der Reparatur, solange noch alles da ist.
     */
    private function unconfirmed(): string
    {
        return $this->tell($this->Translate('Nothing was changed. In scripts, pass true as the last parameter to confirm the change.'), '⚠️');
    }

    private function journalNote(): array
    {
        return count($this->surplusEntries()) == 0 ? [] : [$this->Translate('ℹ️ The journal is now longer than set. Nothing is removed by itself, see "Journal".')];
    }

    private function popup(string $text, string $icon = 'ℹ️'): void
    {
        $this->UpdateFormField('PopupDismiss', 'visible', false);
        $this->UpdateFormField('PopupText', 'caption', $icon . ' ' . $text);
        $this->UpdateFormField('Popup', 'visible', false);
        $this->UpdateFormField('Popup', 'visible', true);
    }
}
