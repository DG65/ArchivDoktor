<?php

declare(strict_types=1);

namespace ArchivDoktor;

/**
 * Archivzugriff über die AC_-Funktionen von Symcon.
 */
class SymconArchive implements ArchiveGateway
{
    //Hartes Limit von AC_GetLoggedValues laut Dokumentation
    private const READ_LIMIT = 10000;
    private const WRITE_CHUNK = 5000;
    //So voll soll ein Stück beim stückweisen Lesen werden, mit Reserve für dichtere Stellen
    private const FILL = 0.8;

    private int $archiveID;

    public function __construct(int $archiveID)
    {
        $this->archiveID = $archiveID;
    }

    /**
     * AC_GetLoggedValues liefert die neuesten Werte zuerst und höchstens 10.000 je Aufruf.
     * Bei vollem Block wird vor dem ältesten erhaltenen Wert weitergelesen.
     */
    public function read(int $variableID, int $from, int $to): array
    {
        //0 hätte die Sonderbedeutung "von Anfang an" bzw. "bis jetzt"
        $from = max(1, $from);
        $out = [];
        $end = $to;
        while ($end >= $from) {
            $chunk = AC_GetLoggedValues($this->archiveID, $variableID, $from, $end, 0);
            $n = count($chunk);
            if ($n == 0) {
                break;
            }
            foreach ($chunk as $row) {
                $out[] = [(int) $row['TimeStamp'], (float) $row['Value']];
            }
            if ($n < self::READ_LIMIT) {
                break;
            }
            $end = (int) $chunk[$n - 1]['TimeStamp'] - 1;
        }
        return array_reverse($out);
    }

    /**
     * Die letzten $limit Werte vor $before, aufsteigend.
     */
    public function readBefore(int $variableID, int $before, int $limit): array
    {
        if ($before <= 1) {
            return [];
        }
        $out = [];
        foreach (AC_GetLoggedValues($this->archiveID, $variableID, 1, $before - 1, $limit) as $row) {
            $out[] = [(int) $row['TimeStamp'], (float) $row['Value']];
        }
        return array_reverse($out);
    }

    /**
     * Alle Werte aufsteigend, stückweise gelesen: Im Speicher liegen nie mehr als READ_LIMIT Werte,
     * auch wenn eine Variable mehrmals pro Sekunde geloggt wird. Jeder Zugriff kostet unabhängig von der
     * Menge Zeit, deshalb richtet sich das Zeitfenster nach der Dichte, sodass die Stücke fast voll sind.
     *
     * @return \Generator<array{0:int,1:float}>
     */
    public function stream(int $variableID, int $from, int $to, int $window = 86400): \Generator
    {
        $from = max(1, $from);
        while ($from <= $to) {
            $end = min($to, $from + $window - 1);
            $chunk = AC_GetLoggedValues($this->archiveID, $variableID, $from, $end, 0);
            $n = count($chunk);
            if ($n >= self::READ_LIMIT && $end > $from) {
                //Abgeschnitten, es fehlen die ältesten Werte: kleineres Fenster
                $covered = $end - (int) $chunk[$n - 1]['TimeStamp'] + 1;
                $window = max(1, min(intdiv($end - $from + 1, 2), (int) ($covered * self::FILL)));
                continue;
            }
            for ($i = $n - 1; $i >= 0; $i--) {
                yield [(int) $chunk[$i]['TimeStamp'], (float) $chunk[$i]['Value']];
            }
            $window = max(1, (int) (($end - $from + 1) * min(8.0, self::READ_LIMIT * self::FILL / max(1, $n))));
            $from = $end + 1;
        }
    }

    /**
     * Die ersten $limit Werte nach $after, aufsteigend.
     */
    public function readAfter(int $variableID, int $after, int $until, int $limit): array
    {
        $out = [];
        foreach ($this->stream($variableID, $after + 1, $until, 3600) as $record) {
            $out[] = $record;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    public function delete(int $variableID, int $from, int $to): int
    {
        //Start = Ende = 0 würde das Logging abschalten und die Variable aus dem Archiv entfernen.
        //Dasselbe passiert bei abgeschaltetem Logging, wenn der Zeitraum alle Werte umfasst.
        if ($from < 1 || $to < $from) {
            throw new \InvalidArgumentException('Invalid range for deletion.');
        }
        if (!AC_GetLoggingStatus($this->archiveID, $variableID)) {
            throw new \RuntimeException('Logging is not active, nothing is changed.');
        }
        return (int) AC_DeleteVariableData($this->archiveID, $variableID, $from, $to);
    }

    public function add(int $variableID, array $records): bool
    {
        if (!AC_GetLoggingStatus($this->archiveID, $variableID)) {
            throw new \RuntimeException('Logging is not active, nothing is changed.');
        }
        usort($records, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        //Der Wert muss zum Typ der Variable passen
        $integer = IPS_GetVariable($variableID)['VariableType'] == 1;
        foreach (array_chunk($records, self::WRITE_CHUNK) as $chunk) {
            $rows = [];
            foreach ($chunk as $r) {
                //Nur TimeStamp und Value, weitere Felder (Duration) lehnt das Archiv ab
                $rows[] = ['TimeStamp' => (int) $r[0], 'Value' => $integer ? (int) round($r[1]) : (float) $r[1]];
            }
            if (!AC_AddLoggedValues($this->archiveID, $variableID, $rows)) {
                return false;
            }
        }
        return true;
    }

    public function reaggregate(int $variableID): bool
    {
        return (bool) AC_ReAggregateVariable($this->archiveID, $variableID);
    }
}

/**
 * Journal als Media-Dokumente unterhalb der Instanz: im Objektbaum sichtbar, im Backup
 * enthalten und mit der Instanz gelöscht. Die Kopfdaten stehen in der Objekt-Info, damit
 * die Liste nicht jede Datei öffnen muss.
 */
class MediaJournalStore implements JournalStore
{
    private const MEDIA_DOCUMENT = 5;
    private const OBJECT_MEDIA = 5;

    private int $instanceID;

    public function __construct(int $instanceID)
    {
        $this->instanceID = $instanceID;
    }

    public function save(array $entry): void
    {
        $ident = self::ident($entry['ID']);
        $mediaID = $this->find($ident);
        if ($mediaID == 0) {
            $mediaID = IPS_CreateMedia(self::MEDIA_DOCUMENT);
            IPS_SetParent($mediaID, $this->instanceID);
            IPS_SetIdent($mediaID, $ident);
            IPS_SetMediaFile($mediaID, 'media/ArchivDoktor_' . $this->instanceID . '_' . $entry['ID'] . '.json', false);
        }
        IPS_SetName($mediaID, 'Journal ' . date('d.m.Y H:i:s', (int) $entry['Created']) . ' #' . $entry['VariableID']);
        $head = $entry;
        unset($head['Blocks']);
        IPS_SetInfo($mediaID, json_encode($head));
        IPS_SetMediaContent($mediaID, base64_encode(json_encode($entry)));
    }

    public function load(string $id): ?array
    {
        $mediaID = $this->find(self::ident($id));
        if ($mediaID == 0) {
            return null;
        }
        $entry = json_decode(base64_decode(IPS_GetMediaContent($mediaID)), true);
        return is_array($entry) ? $entry : null;
    }

    public function listEntries(): array
    {
        $entries = [];
        foreach ($this->mediaIDs() as $mediaID) {
            $head = json_decode(IPS_GetObject($mediaID)['ObjectInfo'], true);
            if (is_array($head) && isset($head['ID'])) {
                $entries[] = $head;
            }
        }
        usort($entries, function ($a, $b)
        {
            return [$b['Created'], $b['ID']] <=> [$a['Created'], $a['ID']];
        });
        return $entries;
    }

    /**
     * Entfernt einen Eintrag endgültig. Von selbst geschieht das nie.
     */
    public function delete(string $id): void
    {
        $mediaID = $this->find(self::ident($id));
        if ($mediaID != 0) {
            IPS_DeleteMedia($mediaID, true);
        }
    }

    private static function ident(string $id): string
    {
        return 'J' . preg_replace('/[^A-Za-z0-9_]/', '', $id);
    }

    private function mediaIDs(): array
    {
        $ids = [];
        foreach (IPS_GetChildrenIDs($this->instanceID) as $childID) {
            $object = IPS_GetObject($childID);
            if ($object['ObjectType'] == self::OBJECT_MEDIA && strpos($object['ObjectIdent'], 'J') === 0) {
                $ids[] = $childID;
            }
        }
        return $ids;
    }

    private function find(string $ident): int
    {
        foreach ($this->mediaIDs() as $mediaID) {
            if (IPS_GetObject($mediaID)['ObjectIdent'] === $ident) {
                return $mediaID;
            }
        }
        return 0;
    }
}
