<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Ersetzt die Werte eines Messwerts in einem Zeitraum durch die eines anderen oder durch die Summe
 * mehrerer. Geschrieben wird nur, was vorher in der Vorschau stand.
 */
trait ReplaceValues
{
    /**
     * Rechnet aus, was geschrieben würde, und zeigt es. Ändert nichts am Archiv.
     *
     * @param string $From    Zeitstempel oder Wert eines SelectDateTime
     * @param string $To      ebenso
     * @param string $Sources JSON-Liste der Quellvariablen, leere Auswahlfelder werden übergangen
     */
    public function PreviewReplace(int $TargetID, string $From, string $To, string $Sources)
    {
        $this->SetBuffer('Replace', '');
        $this->UpdateFormField('ReplaceButton', 'visible', false);
        $from = self::moment($From);
        $to = self::moment($To);
        $list = json_decode($Sources, true);
        //Ein leeres Auswahlfeld liefert je nach Symcon 0 oder 1, echte Variablen beginnen bei 10000
        $sources = array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []), function ($id)
        {
            return $id >= self::FIRST_ID;
        })));
        try {
            $plan = $this->replacePlan($TargetID, $from, $to, $sources);
        } catch (\RuntimeException $e) {
            return $this->tell($e->getMessage(), '⚠️');
        }
        $this->SetBuffer('Replace', json_encode(['target' => $TargetID, 'from' => $from, 'to' => $to, 'sources' => $sources, 'hash' => $plan['hash']]));

        $names = implode(' + ', array_map(function ($id)
        {
            return $this->variableName($id);
        }, $sources));
        $unit = VariableUnit::read($TargetID);
        $lines = array_merge([
            $this->Translate('Preview, nothing was changed:'),
            $this->variableName($TargetID) . ' ← ' . $names,
            sprintf($this->Translate('%s to %s: %d values removed, %d written.'), date('d.m.Y H:i:s', $from), date('d.m.Y H:i:s', $to), count($plan['removed']), count($plan['add'])),
            sprintf($this->Translate('Average so far %s, afterwards %s.'), $plan['before'] === null ? '?' : trim($this->number($plan['before']) . ' ' . $unit), trim($this->number($plan['after']) . ' ' . $unit))
        ], $plan['warnings']);
        $text = implode("\n", $lines);

        $archive = new SymconArchive($this->getArchiveID());
        $around = array_merge($archive->readBefore($TargetID, $from, self::CURVE_AROUND), self::thin($plan['removed'], self::CURVE_INSIDE), $archive->readAfter($TargetID, $to, time(), self::CURVE_AROUND));
        $svg = CurveImage::svg($around, $from, $to, false, function (float $value)
        {
            return $this->number($value);
        }, self::thin($plan['add'], self::CURVE_INSIDE));
        $this->UpdateFormField('ReplaceButton', 'confirm', implode(' ', array_merge(
            [sprintf($this->Translate('%s: %d values from %s to %s will be replaced by %d values. The original values go into the journal.'), $this->variableName($TargetID), count($plan['removed']), date('d.m.Y H:i:s', $from), date('d.m.Y H:i:s', $to), count($plan['add']))],
            $plan['warnings'],
            [$this->Translate('Continue?')]
        )));
        $this->UpdateFormField('ReplaceButton', 'visible', true);
        if ($svg === '') {
            return $this->tell($text);
        }
        $this->showCurvePopup($text, $svg, false, false);
        return $text;
    }

    /**
     * Schreibt genau das, was die letzte Vorschau gezeigt hat.
     *
     * @param bool $Confirmed true = die Änderung ist gewollt. Das Formular fragt vorher nach, Skripte bestätigen damit selbst
     */
    public function ReplacePreviewed(bool $Confirmed)
    {
        if (!$Confirmed) {
            return $this->unconfirmed();
        }
        $wanted = json_decode($this->GetBuffer('Replace'), true);
        if (!is_array($wanted)) {
            return $this->tell($this->Translate('Please look at the preview first.'), '⚠️');
        }
        $this->SetBuffer('Replace', '');
        $this->UpdateFormField('ReplaceButton', 'visible', false);
        $target = (int) $wanted['target'];
        try {
            $plan = $this->replacePlan($target, $wanted['from'], $wanted['to'], $wanted['sources']);
            if ($plan['hash'] !== $wanted['hash']) {
                return $this->tell($this->Translate('The archive has changed since the preview, nothing was written. Please look at the preview again.'), '⚠️');
            }
            $label = sprintf($this->Translate('Replaced by %s'), '#' . implode(' + #', $wanted['sources']));
            $entry = $this->engine()->apply($target, [['from' => $wanted['from'], 'to' => $wanted['to'], 'add' => $plan['add']]], $label, 'replaced');
        } catch (\Throwable $e) {
            $this->updateFields($this->journalFields());
            return $this->tell(sprintf($this->Translate('#%d: ERROR – %s'), $target, $this->Translate($e->getMessage())), '⛔');
        }
        $lines = [sprintf($this->Translate('#%d: %d values removed, %d written. You can undo this in the journal.'), $target, $entry['Removed'], $entry['Added'])];
        $lines[] = $entry['Reaggregated']
            ? $this->Translate('Reaggregation runs in the background (progress in the message window).')
            : $this->Translate('Reaggregation could not be started, please start it in the archive control.');
        $lines = array_merge($lines, $this->balanceNote(), $this->journalNote());
        $this->LogMessage(implode(' | ', $lines), KL_NOTIFY);
        $range = json_decode($this->GetBuffer('LastRange'), true);
        if (is_array($range) && $this->GetBuffer('Check') === '' && in_array($target, array_column($this->loadFindings(), 'VariableID'))) {
            $this->recheck([$target], (int) $range[0], (int) $range[1]);
        }
        $this->updateFields($this->journalFields());
        return $this->tell(implode("\n", $lines), '✅');
    }

    /**
     * Übernimmt Variable und Zeitraum des Befunds, dessen Kurve gerade offen ist.
     */
    public function UseForReplace()
    {
        foreach ($this->loadFindings() as $finding) {
            if ($finding['ID'] !== $this->GetBuffer('CurveID')) {
                continue;
            }
            $this->SetBuffer('Replace', '');
            $this->updateFields([
                'CurvePopup'    => ['visible' => false],
                'ReplacePanel'  => ['visible' => true, 'expanded' => true],
                'ReplaceButton' => ['visible' => false],
                'ReplaceTarget' => ['value' => (int) $finding['VariableID']],
                'ReplaceFrom'   => ['value' => self::dateTimeValue((int) $finding['From'])],
                'ReplaceTo'     => ['value' => self::dateTimeValue(max((int) $finding['From'], (int) $finding['To']))]
            ]);
            return;
        }
    }

    /**
     * @throws \RuntimeException mit fertig übersetztem Text, wenn es so nicht geht
     */
    private function replacePlan(int $target, int $from, int $to, array $sources): array
    {
        $fail = function (string $text, ...$values)
        {
            throw new \RuntimeException(vsprintf($text, $values));
        };
        $archiveID = $this->getArchiveID();
        if ($archiveID == 0) {
            $fail($this->Translate('No archive instance found.'));
        }
        if ($target < self::FIRST_ID || count($sources) == 0) {
            $fail($this->Translate('Please choose the variable to correct and at least one source.'));
        }
        if ($from <= 0 || $to <= 0) {
            $fail($this->Translate('Please enter From and To.'));
        }
        if ($to < $from || $to >= time()) {
            $fail($this->Translate('The time range must be in the past and must not be empty.'));
        }
        if (in_array($target, $sources, true)) {
            $fail($this->Translate('A variable cannot be its own source.'));
        }
        foreach (array_merge([$target], $sources) as $id) {
            $problem = $this->checkVariable($archiveID, $id);
            if ($problem !== '') {
                $fail('%s: %s', $this->variableName($id), $problem);
            }
            if (AC_GetAggregationType($archiveID, $id) == self::AGGREGATION_COUNTER) {
                $fail($this->Translate('%s is a counter. This works for measured values only. Gaps of counters are filled along another counter if you enter it as reference under "Fine tuning".'), $this->variableName($id));
            }
        }
        $reason = ProtectedVariable::reason($target, false);
        if ($reason !== '') {
            $fail('%s: %s', $this->variableName($target), $this->Translate(ProtectedVariable::REASONS[$reason]));
        }

        $warnings = [];
        $unit = VariableUnit::read($target);
        $archive = new SymconArchive($archiveID);
        $now = [];
        $events = [];
        $count = 0;
        foreach ($sources as $i => $id) {
            $other = VariableUnit::read($id);
            $factor = VariableUnit::factor($other, $unit);
            if ($factor === null) {
                if ($other !== '' && $unit !== '') {
                    $fail($this->Translate('%s has the unit %s, but %s is needed.'), $this->variableName($id), $other, $unit);
                }
                $factor = 1.0;
                $warnings[] = sprintf($this->Translate('⚠️ The unit of %s cannot be compared, the numbers are taken over unchanged.'), $this->variableName($id));
            }
            $start = $archive->readBefore($id, $from + 1, 1);
            if (count($start) == 0) {
                $fail($this->Translate('%s has no value at the beginning of the time range.'), $this->variableName($id));
            }
            $now[$i] = $start[0][1] * $factor;
            $inside = 0;
            foreach ($archive->stream($id, $from + 1, $to) as $r) {
                $events[$r[0]][$i] = $r[1] * $factor;
                $inside++;
                if (++$count > self::MAX_SHIFT_RECORDS) {
                    $fail($this->Translate('Too many values, please choose a shorter time range.'));
                }
            }
            if ($inside == 0) {
                $warnings[] = sprintf($this->Translate('⚠️ %s has no new value in the time range, the last one (%s) is used throughout.'), $this->variableName($id), $this->number($now[$i]));
            }
        }
        if ($count == 0) {
            $fail($this->Translate('None of the sources has a new value in the time range.'));
        }
        ksort($events);
        $integer = IPS_GetVariable($target)['VariableType'] == 1;
        $sum = function () use (&$now, $integer): float
        {
            return $integer ? round(array_sum($now)) : (float) array_sum($now);
        };
        $add = [[$from, $sum()]];
        foreach ($events as $ts => $values) {
            foreach ($values as $i => $value) {
                $now[$i] = $value;
            }
            //Das Archiv speichert nur Änderungen
            if (abs($sum() - $add[count($add) - 1][1]) > 1e-9) {
                $add[] = [$ts, $sum()];
            }
        }
        $removed = [];
        foreach ($archive->stream($target, $from, $to) as $r) {
            $removed[] = $r;
            if (count($removed) > self::MAX_SHIFT_RECORDS) {
                $fail($this->Translate('Too many values, please choose a shorter time range.'));
            }
        }
        $previous = $archive->readBefore($target, $from, 1);
        if (count($this->compactedVariables([$target])) > 0) {
            $warnings[] = $this->Translate('⚠️ Compaction is configured in the archive for this variable. Symcon may merge further values afterwards, "Undo" does not bring those back.');
        }
        $billing = $this->billingVariables();
        if (isset($billing[$target])) {
            $warnings[] = $this->billingWarning([$billing[$target]]);
        }
        return [
            'add'      => $add,
            'removed'  => $removed,
            'before'   => self::average(array_merge($previous, $removed), $from, $to),
            'after'    => (float) self::average($add, $from, $to),
            'warnings' => $warnings,
            'hash'     => md5(json_encode([$add, $removed]))
        ];
    }

    /**
     * Zeitgewichtetes Mittel, null wenn am Anfang kein Wert bekannt ist.
     */
    private static function average(array $records, int $from, int $to): ?float
    {
        if (count($records) == 0 || $records[0][0] > $from) {
            return null;
        }
        if ($to <= $from) {
            return (float) $records[count($records) - 1][1];
        }
        $sum = 0.0;
        foreach ($records as $i => $r) {
            $sum += $r[1] * max(0, min($to, $records[$i + 1][0] ?? $to) - max($from, $r[0]));
        }
        return $sum / ($to - $from);
    }

    /**
     * Höchstens $most Werte, gleichmäßig verteilt, nur für das Bild.
     */
    private static function thin(array $records, int $most): array
    {
        $step = max(1, (int) ceil(count($records) / $most));
        return array_values(array_filter($records, function ($i) use ($step)
        {
            return $i % $step == 0;
        }, ARRAY_FILTER_USE_KEY));
    }

    private static function moment(string $value): int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $v = json_decode($value, true);
        if (!is_array($v) || !checkdate((int) ($v['month'] ?? 0), (int) ($v['day'] ?? 0), max(1, (int) ($v['year'] ?? 0))) || $v['year'] < 1971) {
            return 0;
        }
        return (int) mktime((int) ($v['hour'] ?? 0), (int) ($v['minute'] ?? 0), (int) ($v['second'] ?? 0), (int) $v['month'], (int) $v['day'], (int) $v['year']);
    }

    private static function dateTimeValue(int $ts): string
    {
        return json_encode(array_combine(['year', 'month', 'day', 'hour', 'minute', 'second'], array_map('intval', explode(' ', date('Y n j G i s', $ts)))));
    }
}
