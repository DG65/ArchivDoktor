<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Zugriff auf das Archiv. Datensätze sind immer [[ts, wert], ...] aufsteigend.
 */
interface ArchiveGateway
{
    public function read(int $variableID, int $from, int $to): array;

    /** Die letzten $limit Werte vor $before */
    public function readBefore(int $variableID, int $before, int $limit): array;

    /** Die ersten $limit Werte nach $after, höchstens bis $until */
    public function readAfter(int $variableID, int $after, int $until, int $limit): array;

    public function delete(int $variableID, int $from, int $to): int;

    public function add(int $variableID, array $records): bool;

    public function reaggregate(int $variableID): bool;
}

/**
 * Ablage der Reparaturprotokolle.
 */
interface JournalStore
{
    public function save(array $entry): void;

    public function load(string $id): ?array;

    /** Kopfdaten aller Einträge, neueste zuerst */
    public function listEntries(): array;
}

/**
 * Führt Reparaturblöcke aus und macht sie rückgängig. Vor jeder Änderung wird der
 * Originalinhalt ins Journal geschrieben.
 */
class RepairEngine
{
    public const STATE_PENDING = 'pending';
    public const STATE_APPLIED = 'applied';
    public const STATE_FAILED = 'failed';
    public const STATE_UNDONE = 'undone';

    private ArchiveGateway $archive;
    private JournalStore $journal;
    /** @var callable */
    private $clock;
    /** @var callable */
    private $translate;

    public function __construct(ArchiveGateway $archive, JournalStore $journal, ?callable $clock = null, ?callable $translate = null)
    {
        $this->translate = $translate ?? function (string $text)
        {
            return $text;
        };
        $this->archive = $archive;
        $this->journal = $journal;
        $this->clock = $clock ?? 'time';
    }

    /**
     * @param array  $blocks [['from' => int, 'to' => int, 'add' => [[ts, wert], ...]], ...]
     * @param string $kind   Art für GetRepairedPeriods(), leer = ergibt sich aus den Blöcken
     *
     * @return array Journal-Eintrag
     */
    public function apply(int $variableID, array $blocks, string $label, string $kind = ''): array
    {
        usort($blocks, function ($a, $b)
        {
            return $a['from'] <=> $b['from'];
        });
        $now = ($this->clock)();
        $lastTo = 0;
        foreach ($blocks as $block) {
            if ($block['from'] < 1 || $block['to'] < $block['from']) {
                throw new \InvalidArgumentException($this->text('Invalid time range in repair block.'));
            }
            if ($block['from'] <= $lastTo) {
                throw new \InvalidArgumentException($this->text('Repair blocks overlap.'));
            }
            if ($block['to'] > $now) {
                throw new \InvalidArgumentException($this->text('Repair block reaches into the future.'));
            }
            foreach ($block['add'] as $r) {
                if ($r[0] < $block['from'] || $r[0] > $block['to']) {
                    throw new \InvalidArgumentException($this->text('New value lies outside its block.'));
                }
            }
            $lastTo = $block['to'];
        }

        $entry = [
            'ID'         => date('Ymd_His', $now) . '_' . $variableID . '_' . substr(md5(json_encode($blocks)), 0, 6),
            'Created'    => $now,
            'VariableID' => $variableID,
            'Label'      => $label,
            'Kind'       => $kind,
            'State'      => self::STATE_PENDING,
            'Removed'    => 0,
            'Added'      => 0,
            'Blocks'     => []
        ];
        foreach ($blocks as $block) {
            $removed = $this->archive->read($variableID, $block['from'], $block['to']);
            $entry['Blocks'][] = [
                'From'    => $block['from'],
                'To'      => $block['to'],
                'Removed' => $removed,
                'Added'   => $block['add'],
                //Kann nach der Reparatur durch die Verdichtung verschwinden, siehe undoBlock()
                'Next'    => $this->archive->readAfter($variableID, $block['to'], $now, 1)[0] ?? null
            ];
            $entry['Removed'] += count($removed);
            $entry['Added'] += count($block['add']);
        }

        //Erst das Journal, dann das Archiv. Ohne nachweislich gespeicherte Originalwerte
        //wird nichts angefasst.
        $this->journal->save($entry);
        if (!self::sameBlocks($this->journal->load($entry['ID']), $entry)) {
            throw new \RuntimeException($this->text('The journal could not be saved. Nothing was changed in the archive.'));
        }

        $done = [];
        try {
            foreach ($entry['Blocks'] as $block) {
                $done[] = $block;
                $this->replace($variableID, $block['From'], $block['To'], $block['Added']);
            }
        } catch (\Throwable $e) {
            $restored = $this->restore($variableID, $done);
            $entry['State'] = self::STATE_FAILED;
            $entry['Error'] = $e->getMessage();
            $this->journal->save($entry);
            $this->archive->reaggregate($variableID);
            throw new \RuntimeException($e->getMessage() . ' ' . ($restored
                ? $this->text('The original values were restored.')
                : sprintf($this->text('WARNING: Restoring failed, the original values are in journal %s.'), $entry['ID'])));
        }

        $entry['State'] = self::STATE_APPLIED;
        $entry['Reaggregated'] = $this->archive->reaggregate($variableID);
        $this->journal->save($entry);
        return $entry;
    }

    /**
     * Stellt die Originalwerte eines Journal-Eintrags wieder her. Bricht ohne Änderung ab,
     * wenn im Archiv nicht mehr das steht, was die Reparatur geschrieben hat.
     */
    public function undo(string $id): array
    {
        $entry = $this->journal->load($id);
        if ($entry === null) {
            throw new \RuntimeException($this->text('Journal entry not found.'));
        }
        //"pending" bleibt stehen, wenn das Skript nach dem Schreiben abgebrochen wurde. Der
        //Vergleich unten stellt sicher, dass die Reparatur dann vollständig im Archiv steht.
        if ($entry['State'] !== self::STATE_APPLIED && $entry['State'] !== self::STATE_PENDING) {
            throw new \RuntimeException(sprintf($this->text('This entry cannot be undone (state: %s).'), $this->text($entry['State'])));
        }
        $variableID = (int) $entry['VariableID'];

        $current = [];
        foreach ($entry['Blocks'] as $i => $block) {
            $current[$i] = $this->archive->read($variableID, $block['From'], $block['To']);
            $before = $this->archive->readBefore($variableID, $block['From'], 1)[0] ?? null;
            if (!self::sameExceptRepeated($current[$i], $block['Added'], $before)) {
                throw new \RuntimeException($this->text('The archive has changed since the repair. Nothing was undone.'));
            }
        }
        $done = [];
        try {
            foreach (array_reverse($entry['Blocks'], true) as $i => $block) {
                $target = $this->undoBlock($variableID, $block);
                $done[] = ['From' => $target['From'], 'To' => $target['To'], 'Removed' => $current[$i]];
                $this->replace($variableID, $target['From'], $target['To'], $target['Removed']);
            }
        } catch (\Throwable $e) {
            //Alle Blöcke wieder in den reparierten Zustand bringen, damit nichts halb fertig ist
            $restored = $this->restore($variableID, $done);
            $this->archive->reaggregate($variableID);
            throw new \RuntimeException($e->getMessage() . ' ' . ($restored
                ? $this->text('The repaired state was restored.')
                : sprintf($this->text('WARNING: The archive is incomplete, the values are in journal %s.'), $entry['ID'])));
        }
        $entry['State'] = self::STATE_UNDONE;
        $entry['Undone'] = ($this->clock)();
        $entry['Reaggregated'] = $this->archive->reaggregate($variableID);
        $this->journal->save($entry);
        return $entry;
    }

    /**
     * Stützwerte, die Reparaturen dieser Variable in Lücken geschrieben haben. Verschobene Werte
     * gehören nicht dazu, das sind echte: Dort hat die Reparatur auch etwas entfernt.
     *
     * @return array [ts => wert]
     */
    public static function filledPoints(JournalStore $journal, int $variableID): array
    {
        $points = [];
        foreach ($journal->listEntries() as $head) {
            if ((int) $head['VariableID'] !== $variableID || !in_array($head['State'], [self::STATE_APPLIED, self::STATE_PENDING], true)) {
                continue;
            }
            foreach ($journal->load($head['ID'])['Blocks'] ?? [] as $block) {
                if (count($block['Removed']) == 0) {
                    foreach ($block['Added'] as $r) {
                        $points[(int) $r[0]] = (float) $r[1];
                    }
                }
            }
        }
        return $points;
    }

    /**
     * Vergleich mit Toleranz, weil das Archiv Fließkommawerte beim Speichern runden kann.
     */
    public static function sameRecords(array $a, array $b): bool
    {
        if (count($a) != count($b)) {
            return false;
        }
        foreach ($a as $i => $r) {
            if ((int) $r[0] !== (int) $b[$i][0]) {
                return false;
            }
            if (abs($r[1] - $b[$i][1]) > 0.0005 + 1e-9 * abs((float) $r[1])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Wie sameRecords, aber im Archiv dürfen Werte fehlen, die gleich ihrem Vorgänger sind. Ist für
     * die Variable eine Verdichtung eingestellt, entfernt Symcon sie bei der Neuaggregation.
     */
    private static function sameExceptRepeated(array $current, array $written, ?array $before): bool
    {
        $next = 0;
        $last = $before;
        foreach ($written as $r) {
            if (isset($current[$next]) && self::sameRecords([$current[$next]], [$r])) {
                $next++;
            } elseif ($last === null || !self::sameRecords([[0, $r[1]]], [[0, $last[1]]])) {
                return false;
            }
            $last = $r;
        }
        return $next == count($current);
    }

    /**
     * Was beim Rückgängigmachen zu schreiben ist. Hat die Verdichtung den ersten Wert nach der
     * Reparatur entfernt, weil er gleich dem reparierten war, kommt er mit zurück. Sonst bliebe
     * der alte Fehlwert bis zum übernächsten Wert stehen.
     */
    private function undoBlock(int $variableID, array $block): array
    {
        $next = $block['Next'] ?? null;
        if ($next === null || count($this->archive->read($variableID, $block['To'] + 1, (int) $next[0])) > 0) {
            return $block;
        }
        $last = count($block['Added']) > 0
            ? $block['Added'][count($block['Added']) - 1]
            : ($this->archive->readBefore($variableID, $block['From'], 1)[0] ?? null);
        if ($last !== null && self::sameRecords([[0, $next[1]]], [[0, $last[1]]])) {
            $block['To'] = (int) $next[0];
            $block['Removed'][] = $next;
        }
        return $block;
    }

    /**
     * Steht im Journal wirklich das, was gespeichert werden sollte?
     */
    private static function sameBlocks(?array $stored, array $entry): bool
    {
        if ($stored === null || count($stored['Blocks'] ?? []) != count($entry['Blocks'])) {
            return false;
        }
        foreach ($entry['Blocks'] as $i => $block) {
            $other = $stored['Blocks'][$i];
            //== statt ===, weil JSON aus 5.0 eine 5 macht
            if ($other['From'] != $block['From'] || $other['To'] != $block['To']
                || $other['Removed'] != $block['Removed'] || $other['Added'] != $block['Added']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Inhalt eines Zeitbereichs ersetzen und jeden Schritt am Archiv nachprüfen.
     */
    private function replace(int $variableID, int $from, int $to, array $records): void
    {
        if (count($this->archive->read($variableID, $from, $to)) > 0) {
            $this->archive->delete($variableID, $from, $to);
            if (count($this->archive->read($variableID, $from, $to)) > 0) {
                throw new \RuntimeException($this->text('Deleting from the archive failed.'));
            }
        }
        if (count($records) == 0) {
            return;
        }
        if (!$this->archive->add($variableID, $records)
            || !self::sameRecords($this->archive->read($variableID, $from, $to), $records)) {
            throw new \RuntimeException($this->text('Writing to the archive failed.'));
        }
    }

    /**
     * Bringt die Blöcke auf den Stand 'Removed' zurück. Was schon stimmt, bleibt unberührt.
     */
    private function restore(int $variableID, array $blocks): bool
    {
        $ok = true;
        foreach (array_reverse($blocks) as $block) {
            try {
                if (!self::sameRecords($this->archive->read($variableID, $block['From'], $block['To']), $block['Removed'])) {
                    $this->replace($variableID, $block['From'], $block['To'], $block['Removed']);
                }
            } catch (\Throwable $e) {
                //Die übrigen Blöcke trotzdem versuchen
                $ok = false;
            }
        }
        return $ok;
    }

    private function text(string $text): string
    {
        return ($this->translate)($text);
    }
}
