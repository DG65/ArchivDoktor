<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Journal: nichts verschwindet von selbst. Wird es länger als eingestellt, bietet das Formular an, die
 * ältesten Einträge zu entfernen. Welche Zeiträume repariert wurden, bleibt auch danach bekannt.
 */
trait JournalCare
{
    /**
     * Entfernt die ältesten Einträge über der eingestellten Anzahl. Nur auf Klick.
     *
     * @param bool $Confirmed true = die Änderung ist gewollt. Das Formular fragt vorher nach, Skripte bestätigen damit selbst
     */
    public function CleanJournal(bool $Confirmed)
    {
        if (!$Confirmed) {
            return $this->unconfirmed();
        }
        $old = $this->surplusEntries();
        if (count($old) == 0) {
            $text = $this->Translate('The journal is not longer than set, nothing was removed.');
            $this->popup($text);
            return $text;
        }
        $journal = $this->journal();
        //Erst merken, dann entfernen
        $periods = $this->oldPeriods();
        foreach ($old as $head) {
            $periods = array_merge($periods, self::periodsOf($journal->load($head['ID'])));
        }
        $this->WriteAttributeString('OldPeriods', json_encode($periods));
        foreach ($old as $head) {
            $journal->delete($head['ID']);
        }
        $text = sprintf($this->Translate('%d old journal entries removed. Their repairs stay in the archive but can no longer be undone.'), count($old));
        $this->LogMessage($text, KL_NOTIFY);
        $this->updateFields($this->journalFields());
        $this->popup($text, '✅');
        return $text;
    }

    /**
     * Reparierte Zeiträume, für andere Module: Was dort steht, wurde nicht so gemessen.
     *
     * @param int $From 0 = von Anfang an
     * @param int $To   0 = bis jetzt
     */
    public function GetRepairedPeriods(int $From, int $To)
    {
        $journal = $this->journal();
        $periods = $this->oldPeriods();
        foreach ($journal->listEntries() as $head) {
            if (in_array($head['State'], [RepairEngine::STATE_APPLIED, RepairEngine::STATE_PENDING], true)) {
                $periods = array_merge($periods, self::periodsOf($journal->load($head['ID'])));
            }
        }
        $periods = array_values(array_filter($periods, function ($period) use ($From, $To)
        {
            return ($From <= 0 || $period['to'] >= $From) && ($To <= 0 || $period['from'] <= $To);
        }));
        usort($periods, function ($a, $b)
        {
            return [$a['from'], $a['variableID']] <=> [$b['from'], $b['variableID']];
        });
        return ['contractVersion' => '1.0', 'periods' => $periods];
    }

    private function journal(): MediaJournalStore
    {
        return new MediaJournalStore($this->InstanceID);
    }

    private static function periodsOf(?array $entry): array
    {
        if ($entry === null || !in_array($entry['State'], [RepairEngine::STATE_APPLIED, RepairEngine::STATE_PENDING], true)) {
            return [];
        }
        $periods = [];
        foreach ($entry['Blocks'] as $block) {
            $removed = count($block['Removed']);
            $added = count($block['Added']);
            if (($entry['Kind'] ?? '') !== '') {
                $kind = $entry['Kind'];
            } elseif ($removed == 0) {
                $kind = 'filled';
            } elseif ($added < $removed) {
                $kind = 'deleted';
            } else {
                $kind = $added == $removed ? 'shifted' : 'replaced';
            }
            $periods[] = [
                'variableID' => (int) $entry['VariableID'],
                'from'       => (int) $block['From'],
                'to'         => (int) $block['To'],
                'kind'       => $kind,
                'estimated'  => $kind === 'filled',
                'repairedAt' => (int) $entry['Created'],
                'journalID'  => $entry['ID']
            ];
        }
        return $periods;
    }

    private function oldPeriods(): array
    {
        $periods = json_decode($this->ReadAttributeString('OldPeriods'), true);
        return is_array($periods) ? $periods : [];
    }

    /**
     * Die ältesten Einträge über der eingestellten Anzahl. Unvollständige bleiben immer stehen.
     */
    private function surplusEntries(): array
    {
        $old = array_slice($this->journal()->listEntries(), max(1, $this->ReadPropertyInteger('JournalCount')));
        return array_values(array_filter($old, function ($head)
        {
            return $head['State'] !== RepairEngine::STATE_PENDING;
        }));
    }

    /**
     * Hinweis und Knopf, solange das Journal länger ist als eingestellt.
     */
    private function surplusFields(): array
    {
        $old = $this->surplusEntries();
        $count = count($old);
        $until = $count > 0 ? date('d.m.Y H:i', (int) $old[0]['Created']) : '';
        return [
            'JournalHint'  => [
                'visible' => $count > 0,
                'caption' => sprintf($this->Translate('⚠️ The journal is longer than set (%d entries). Nothing is removed by itself. You can remove the oldest %d (up to %s) or raise the number under "Fine tuning".'), $this->ReadPropertyInteger('JournalCount'), $count, $until)
            ],
            'CleanJournal' => [
                'visible' => $count > 0,
                'caption' => $this->Translate('Remove the oldest entries') . ' (' . $count . ')',
                'confirm' => sprintf($this->Translate('The oldest %d journal entries (up to %s) will be deleted for good. The archive stays as it is, but these repairs can no longer be undone. Continue?'), $count, $until)
            ]
        ];
    }
}
