<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Befunde, die der Nutzer als „kein Fehler“ markiert hat. Sie stehen in einem Attribut, überstehen
 * also „Übernehmen“ und Updates, und bleiben bei späteren Prüfungen weg.
 */
trait Dismissed
{
    /**
     * Markiert einen Befund als „kein Fehler“.
     */
    public function Dismiss(string $FindingID)
    {
        return $this->dismissWhere(function (array $finding) use ($FindingID)
        {
            return $finding['ID'] === $FindingID;
        });
    }

    /**
     * Markiert alle angehakten Befunde als „kein Fehler“.
     */
    public function DismissSelected()
    {
        return $this->dismissWhere(function (array $finding)
        {
            return (bool) $finding['Repair'];
        });
    }

    /**
     * Markiert den Befund, dessen Kurve gerade offen ist. So gehen auch reine Hinweise.
     */
    public function DismissShown()
    {
        $this->UpdateFormField('CurvePopup', 'visible', false);
        $this->UpdateFormField('Popup', 'visible', false);
        return $this->Dismiss($this->GetBuffer('CurveID'));
    }

    /**
     * Hebt eine Markierung auf, der Befund erscheint bei der nächsten Prüfung wieder.
     */
    public function Undismiss(string $Key)
    {
        $entries = $this->dismissedEntries();
        if (!isset($entries[$Key])) {
            $text = $this->Translate('Please select an entry in the list first.');
            $this->popup($text);
            return $text;
        }
        unset($entries[$Key]);
        $this->saveDismissed($entries);
        $text = $this->Translate('The finding will be reported again with the next check.');
        $this->popup($text, '✅');
        return $text;
    }

    /**
     * Alle Markierungen, für Skripte.
     */
    public function GetDismissed()
    {
        return array_values($this->dismissedEntries());
    }

    /**
     * Woran ein Befund bei der nächsten Prüfung wiedererkannt wird. Der Wert gehört dazu: Steht an
     * derselben Stelle später etwas anderes, ist es ein neuer Befund.
     */
    private static function dismissKey(array $finding): string
    {
        $key = $finding['VariableID'] . '_' . $finding['Type'];
        if (in_array($finding['Type'], [self::TYPE_NO_COUNTER, StoredTotals::TYPE], true)) {
            //Gilt der Variable als Ganzes, Zeit und Werte hängen am geprüften Zeitraum
            return $key;
        }
        if ($finding['Type'] !== RepeatedError::TYPE) {
            //Ein wiederkehrender Wert hat keine feste Zeit, seine erste Stelle hängt am Zeitraum
            $key .= '_' . $finding['From'];
        }
        return $key . '_' . sprintf('%.4F', (float) ($finding['FirstValue'] ?? 0));
    }

    private function dismissWhere(callable $choose): string
    {
        $entries = $this->dismissedEntries();
        $keep = [];
        $count = 0;
        foreach ($this->loadFindings() as $finding) {
            if (!$choose($finding)) {
                $keep[] = $finding;
                continue;
            }
            $row = $this->findingRows([$finding])[0];
            $key = self::dismissKey($finding);
            $entries[$key] = [
                'Key'        => $key,
                'VariableID' => (int) $finding['VariableID'],
                'Type'       => $finding['Type'],
                'From'       => (int) $finding['From'],
                'To'         => (int) $finding['To'],
                'ReturnTS'   => (int) ($finding['ReturnTS'] ?? 0),
                'Detail'     => $row['Detail'],
                'Created'    => time()
            ];
            $count++;
        }
        if ($count == 0) {
            $text = $this->Translate('No finding selected.');
            $this->popup($text);
            return $text;
        }
        $this->saveDismissed($entries);
        $this->storeFindings($keep);
        $text = sprintf($this->Translate('%d finding(s) marked as no error. They will not be reported again. You can take this back below under "No error".'), $count);
        $this->popup($text, '✅');
        return $text;
    }

    private function dismissedEntries(): array
    {
        $entries = json_decode((string) $this->ReadAttributeString('Dismissed'), true);
        return is_array($entries) ? $entries : [];
    }

    private function saveDismissed(array $entries): void
    {
        //Gelöschte Variablen brauchen keine Markierung mehr
        $entries = array_filter($entries, function ($entry)
        {
            return IPS_VariableExists($entry['VariableID']);
        });
        $this->WriteAttributeString('Dismissed', json_encode($entries));
        $this->updateFields($this->dismissedFields());
    }

    /**
     * Lässt markierte Befunde weg und zählt sie.
     */
    private function withoutDismissed(array $findings, int &$count): array
    {
        $entries = $this->dismissedEntries();
        $keep = array_values(array_filter($findings, function ($finding) use ($entries)
        {
            return !isset($entries[self::dismissKey($finding)]);
        }));
        $count += count($findings) - count($keep);
        return $keep;
    }

    /**
     * Markierte Stellen einer Variable. Dort darf auch die Suche nach Folgefehlern nichts melden,
     * sonst käme dieselbe Stelle unter anderem Namen zurück.
     */
    private function dismissedPlaces(int $variableID): array
    {
        return array_filter($this->dismissedEntries(), function ($entry) use ($variableID)
        {
            //Diese beiden gelten für lange Zeiträume und haben keine einzelne Stelle
            return $entry['VariableID'] == $variableID && !in_array($entry['Type'], [RepeatedError::TYPE, self::TYPE_NO_COUNTER, StoredTotals::TYPE], true);
        });
    }

    private function dismissedFields(): array
    {
        $entries = array_values($this->dismissedEntries());
        usort($entries, function ($a, $b)
        {
            return [$b['Created'], $b['Key']] <=> [$a['Created'], $a['Key']];
        });
        $rows = array_map(function ($entry)
        {
            return [
                'Key'        => $entry['Key'],
                'VariableID' => $this->variableName($entry['VariableID']),
                'TypeText'   => $this->Translate(self::TYPE_TEXT[$entry['Type']] ?? $entry['Type']),
                'Date'       => date('d.m.Y H:i:s', $entry['From']),
                'Detail'     => $entry['Detail'],
                'Created'    => date('d.m.Y H:i', $entry['Created'])
            ];
        }, $entries);
        return [
            'DismissedPanel' => [
                'caption' => '👌  ' . sprintf($this->Translate('No error: %d finding(s)'), count($rows)),
                'visible' => count($rows) > 0 && !$this->layoutHidden('DismissedPanel')
            ],
            'Dismissed' => ['values' => $rows, 'rowCount' => $this->rowCount(count($rows), self::MAX_JOURNAL_ROWS)]
        ];
    }
}
