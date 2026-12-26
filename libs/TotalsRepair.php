<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Falsche oder fehlende Stunden- und Tageswerte: Prüfung vorbereiten und neu berechnen lassen. Symcon
 * rechnet im Hintergrund, deshalb kommen die Variablen einzeln und mit Abstand an die Reihe.
 */
trait TotalsRepair
{
    /**
     * Lässt Symcon die angehakten Variablen neu berechnen. Einzelwerte bleiben, die Stunden- und
     * Tageswerte werden überschrieben, das lässt sich nicht zurücknehmen.
     *
     * @param bool $Confirmed true = die Änderung ist gewollt. Das Formular fragt vorher nach, Skripte bestätigen damit selbst
     */
    public function RecomputeSelected(bool $Confirmed)
    {
        if (!$Confirmed) {
            return $this->unconfirmed();
        }
        if ($this->GetBuffer('Check') !== '') {
            return $this->tell($this->Translate('A check is running. Please wait until it is finished or stop it.'), '⚠️');
        }
        if ($this->GetBuffer('Totals') !== '') {
            return $this->tell($this->Translate('Hour and day values are already being recalculated, please wait.'), '⚠️');
        }
        $queue = [];
        foreach ($this->loadFindings() as $finding) {
            if ($finding['Repair'] && $finding['Action'] === StoredTotals::TYPE) {
                $queue[] = [(int) $finding['VariableID'], 0];
            }
        }
        if (count($queue) == 0) {
            return $this->tell($this->Translate('No finding selected.'));
        }
        $this->SetBuffer('Totals', json_encode(['queue' => $queue, 'total' => count($queue), 'done' => 0, 'failed' => []]));
        $text = sprintf($this->Translate('Hour and day values of %d variable(s) are being recalculated in the background ...'), count($queue));
        $this->showStatus($text);
        $this->SetTimerInterval('Totals', 100);
        return $text;
    }

    /**
     * Wählt zusätzlich alle falschen oder fehlenden Stunden- und Tageswerte aus.
     */
    public function SelectTotals()
    {
        $this->select(function (array $finding)
        {
            return $finding['Repair'] || $finding['Type'] === StoredTotals::TYPE;
        });
    }

    /**
     * Nächste Variable, wird vom Timer aufgerufen.
     */
    public function ContinueTotals()
    {
        $this->SetTimerInterval('Totals', 0);
        $state = json_decode($this->GetBuffer('Totals'), true);
        if (!is_array($state)) {
            return;
        }
        $archiveID = $this->getArchiveID();
        [$variableID, $tries] = array_shift($state['queue']);
        try {
            $started = $this->checkVariable($archiveID, $variableID) === '' && (new SymconArchive($archiveID))->reaggregate($variableID);
        } catch (\Throwable $e) {
            $started = false;
        }
        if ($started) {
            $state['done']++;
            $this->storeFindings(array_values(array_filter($this->loadFindings(), function ($finding) use ($variableID)
            {
                return $finding['VariableID'] != $variableID || $finding['Type'] !== StoredTotals::TYPE;
            })));
        } elseif ($tries + 1 < self::TOTALS_TRIES) {
            //Das Archiv ist vielleicht noch mit einer anderen Variable beschäftigt
            $state['queue'][] = [$variableID, $tries + 1];
        } else {
            $state['failed'][] = $this->variableName($variableID);
        }
        if (count($state['queue']) > 0) {
            $this->SetBuffer('Totals', json_encode($state));
            $this->showStatus(sprintf($this->Translate('Recalculating hour and day values: %d of %d variables started'), $state['done'], $state['total']));
            $this->SetTimerInterval('Totals', $started ? self::TOTALS_PAUSE_MS : self::TOTALS_RETRY_MS);
            return;
        }
        $this->SetBuffer('Totals', '');
        $text = sprintf($this->Translate('Recalculation started for %d of %d variables. Symcon works on it in the background (progress in the message window), then check again.'), $state['done'], $state['total']);
        if (count($state['failed']) > 0) {
            $text .= "\n" . sprintf($this->Translate('Not started: %s. They stay in the list, please try again later.'), implode(', ', $state['failed']));
        }
        $this->LogMessage(str_replace("\n", ' ', $text), KL_NOTIFY);
        $this->showStatus($text);
        $this->popup($text, count($state['failed']) > 0 ? '⚠️' : '✅');
    }

    private function storedTotals(int $archiveID, int $variableID, bool $counter, int $from, int $to): StoredTotals
    {
        $integer = IPS_GetVariable($variableID)['VariableType'] == 1;
        $ignoreZeros = $counter && function_exists('AC_GetCounterIgnoreZeros') && AC_GetCounterIgnoreZeros($archiveID, $variableID);
        //Die gerade beendete Stunde schreibt Symcon vielleicht noch
        return new StoredTotals($counter, $integer, $ignoreZeros, $from, min($to, time() - 3600), function (int $level, int $first, int $last) use ($archiveID, $variableID)
        {
            $values = [];
            foreach (AC_GetAggregatedValues($archiveID, $variableID, $level, $first, $last, 0) as $row) {
                $values[(int) $row['TimeStamp']] = (float) $row['Avg'];
            }
            return $values;
        });
    }

    /**
     * Kurz nach einer Reparatur rechnet Symcon noch, Abweichungen wären dann kein Fehler.
     */
    private function freshlyRepaired(): array
    {
        $ids = [];
        foreach ($this->journal()->listEntries() as $head) {
            if (max((int) $head['Created'], (int) ($head['Undone'] ?? 0)) > time() - self::TOTALS_WAIT) {
                $ids[] = (int) $head['VariableID'];
            }
        }
        return $ids;
    }

    /**
     * Sofortige Verdichtung: Damit entstanden im Test auf Symcon 10.0 falsche Stunden- und Tageswerte.
     */
    private function hasDirectCompaction(int $variableID): bool
    {
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0 || !function_exists('AC_GetCompaction') || $this->checkVariable($archiveID, $variableID) !== '') {
            return false;
        }
        return in_array(-1, array_map('intval', array_column(AC_GetCompaction($archiveID, $variableID), 'MonthOffset')), true);
    }

    private function totalsDetail(array $finding): string
    {
        $parts = [];
        foreach (['Days' => $this->Translate('Days'), 'Hours' => $this->Translate('Hours')] as $key => $name) {
            $counts = [];
            if ($finding[$key]['wrong'] > 0) {
                $counts[] = sprintf($this->Translate('%d wrong'), $finding[$key]['wrong']);
            }
            if ($finding[$key]['missing'] > 0) {
                $counts[] = sprintf($this->Translate('%d missing'), $finding[$key]['missing']);
            }
            if (count($counts) > 0) {
                $parts[] = $name . ': ' . implode(', ', $counts);
            }
        }
        if ($finding['Direct']) {
            $parts[] = $this->Translate('direct compaction');
        }
        return implode(' · ', $parts);
    }

    /**
     * Statt einer Kurve: gespeicherter und richtiger Wert nebeneinander.
     */
    private function showTotals(array $finding): void
    {
        $day = $finding['Level'] == StoredTotals::DAY;
        $lines = [$this->variableName((int) $finding['VariableID']), $this->totalsDetail($finding), sprintf($this->Translate('Checked: %d days, %d hours'), $finding['Days']['checked'], $finding['Hours']['checked']), ''];
        foreach ($finding['Examples'] as [$begin, $stored, $right]) {
            $lines[] = date($day ? 'd.m.Y' : 'd.m.Y H:i', $begin) . ': ' . sprintf($this->Translate('stored %s, from the single values %s'), $stored === null ? $this->Translate('nothing') : $this->number((float) $stored), $this->number((float) $right));
        }
        $lines[] = '';
        $lines[] = $this->Translate('The single values are fine. Only the hour and day values that Symcon stores next to them do not match. Charts and other modules use them.');
        if ($finding['Direct']) {
            $lines[] = $this->Translate('Direct compaction is configured for this variable in the archive. The error can come back after recalculating as long as it is on. This module does not change that setting.');
        }
        $this->popup(implode("\n", $lines));
        //Damit gehen auch Hinweise, die keinen Haken haben
        $this->SetBuffer('CurveID', $finding['ID']);
        $this->UpdateFormField('PopupDismiss', 'visible', true);
    }

    /**
     * Rückfrage vor dem Neuberechnen.
     */
    private function recomputeQuestion(array $findings): string
    {
        $ids = array_column($findings, 'VariableID');
        $question = sprintf($this->Translate('Symcon will recalculate the hour and day values of %d variable(s) from the single values. The old ones are overwritten, this cannot be undone. Continue?'), count($ids));
        $compacted = count($this->compactedVariables($ids));
        return ($compacted > 0 ? sprintf($this->Translate('⚠️ Variables with compaction in the archive: %d. Symcon may merge single values there while recalculating.'), $compacted) . ' ' : '') . $question;
    }

    private function tell(string $text, string $icon = 'ℹ️'): string
    {
        $this->popup($text, $icon);
        return $text;
    }
}
