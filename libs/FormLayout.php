<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Bereich „Formular: Aufbau“: Der Nutzer legt fest, welche Fachbereiche beim Öffnen auf- oder
 * zugeklappt oder ausgeblendet sind und in welcher Reihenfolge sie stehen. Ausgeblendet heißt
 * visible = false, die Felder bleiben im Formular und behalten beim Übernehmen ihre Werte.
 */
trait FormLayout
{
    /**
     * Setzt die Liste im offenen Formular auf Standard. Gespeichert wird erst mit „Übernehmen“.
     */
    public function ResetFormLayout()
    {
        $this->UpdateFormField('FormLayout', 'values', json_encode($this->layoutRows([])));
        $text = $this->Translate('✅ The list is back to default. To save it, click "Apply changes" below.');
        $this->UpdateFormField('FormLayoutStatus', 'caption', $text);
        return $text;
    }

    /** Fachbereiche in Standardreihenfolge: Schlüssel => Name im Formular, Bezeichnung */
    private function layoutPanels(): array
    {
        return [
            'tuning'  => ['TuningPanel', $this->Translate('Fine tuning (optional)')],
            'range'   => ['RangePanel', $this->Translate('Fixed time range (optional)')],
            'replace' => ['ReplacePanel', $this->Translate('Values from other variables (below, with the actions)')],
            'dismissed' => ['DismissedPanel', $this->Translate('"No error" (below, with the actions)')],
            'journal' => ['JournalPanel', $this->Translate('Journal (below, with the actions)')]
        ];
    }

    /** Gespeicherte Angaben je Schlüssel, Unbekanntes und Kaputtes wird übergangen */
    private function layoutSettings(): array
    {
        $rows = json_decode((string) $this->ReadPropertyString('FormLayout'), true);
        $settings = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($this->layoutPanels()[$row['Key'] ?? ''])) {
                $settings[$row['Key']] = $row;
            }
        }
        return $settings;
    }

    private function layoutRows(array $settings): array
    {
        $rows = [];
        $position = 0;
        foreach ($this->layoutPanels() as $key => $panel) {
            $position++;
            $row = $settings[$key] ?? [];
            $rows[] = [
                'Key'    => $key,
                'Panel'  => $panel[1],
                'Opened' => (bool) ($row['Opened'] ?? false),
                'Closed' => (bool) ($row['Closed'] ?? false),
                'Hidden' => (bool) ($row['Hidden'] ?? false),
                'Pos'    => max(1, min(99, (int) ($row['Pos'] ?? $position)))
            ];
        }
        return $rows;
    }

    private function layoutHidden(string $name): bool
    {
        foreach ($this->layoutRows($this->layoutSettings()) as $row) {
            if ($this->layoutPanels()[$row['Key']][0] === $name) {
                return $row['Hidden'];
            }
        }
        return false;
    }

    /** Wendet Auf-/Zuklappen, Ausblenden und Reihenfolge auf die Bereiche in $items an */
    private function applyLayout(array $items): array
    {
        $rows = [];
        foreach ($this->layoutRows($this->layoutSettings()) as $row) {
            $rows[$this->layoutPanels()[$row['Key']][0]] = $row;
        }
        $slots = [];
        foreach ($items as $i => $item) {
            $row = $rows[$item['name'] ?? ''] ?? null;
            if ($row === null) {
                continue;
            }
            if ($row['Hidden']) {
                $items[$i]['visible'] = false;
            } elseif ($row['Closed'] || $row['Opened']) {
                $items[$i]['expanded'] = !$row['Closed'];
            }
            $slots[] = $i;
        }
        //Bei gleicher Position bleibt die Standardreihenfolge
        $panels = array_map(function ($i) use ($items)
        {
            return $items[$i];
        }, $slots);
        usort($panels, function ($a, $b) use ($rows)
        {
            return $rows[$a['name']]['Pos'] <=> $rows[$b['name']]['Pos'];
        });
        foreach ($slots as $n => $i) {
            $items[$i] = $panels[$n];
        }
        return $items;
    }

    private function layoutPanel(): array
    {
        $rows = $this->layoutRows($this->layoutSettings());
        $hidden = array_column(array_filter($rows, function ($row)
        {
            return $row['Hidden'];
        }), 'Panel');
        $box = function (string $caption, string $name): array
        {
            return ['caption' => $caption, 'name' => $name, 'width' => '140px', 'edit' => ['type' => 'CheckBox']];
        };
        return [
            'type'     => 'ExpansionPanel',
            'name'     => 'FormLayoutPanel',
            'expanded' => false,
            'caption'  => count($hidden) == 0 ? '🪟  Form: layout' : sprintf($this->Translate('🪟  Form: layout (%d hidden)'), count($hidden)),
            'items'    => [
                ['type' => 'Label', 'caption' => 'Choose for every area whether it is opened, closed or hidden when the form opens, and where it stands. This takes effect after "Apply changes", the next time the form opens. No tick means default.'],
                ['type' => 'Label', 'caption' => 'Hidden areas lose nothing: their settings stay stored and keep working. The notes at the top and "About this module" always stay in place. "Values from other variables", "No error" and the journal always stand below with the actions. The last two only appear once they contain something.'],
                [
                    'type'                        => 'List',
                    'name'                        => 'FormLayout',
                    'caption'                     => 'Areas',
                    'rowCount'                    => count($rows),
                    'add'                         => false,
                    'delete'                      => false,
                    'loadValuesFromConfiguration' => false,
                    'columns'                     => [
                        ['caption' => 'Key', 'name' => 'Key', 'width' => '0px', 'visible' => false, 'save' => true],
                        ['caption' => 'Area', 'name' => 'Panel', 'width' => 'auto'],
                        $box('Opened', 'Opened'),
                        $box('Closed', 'Closed'),
                        $box('🙈 Hidden', 'Hidden'),
                        ['caption' => 'Position', 'name' => 'Pos', 'width' => '110px', 'edit' => ['type' => 'NumberSpinner', 'minimum' => 1, 'maximum' => 99]]
                    ],
                    'values' => $rows
                ],
                ['type' => 'Label', 'name' => 'FormLayoutStatus', 'caption' => count($hidden) == 0 ? 'No area is hidden.' : sprintf($this->Translate('Hidden: %s. To bring an area back, remove the tick and click "Apply changes".'), implode(', ', $hidden))],
                ['type' => 'Button', 'caption' => '↩️ Reset to default', 'onClick' => 'ARDOK_ResetFormLayout($id);']
            ]
        ];
    }
}
