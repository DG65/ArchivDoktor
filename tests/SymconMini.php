<?php

declare(strict_types=1);

/*
 * Kleiner Symcon-Ersatz für ModuleTest.php: nur die Funktionen, die das Modul benutzt.
 * Das Archiv verhält sich wie in der Symcon-Doku beschrieben. Ein Test an einem echten
 * Symcon wird dadurch nicht ersetzt.
 */

const KL_NOTIFY = 10203;
const IPS_KERNELSTARTED = 10001;
const KR_INIT = 10102;
const KR_READY = 10103;

class Mini
{
    public const ARCHIVE_ID = 10001;
    public static string $language = 'de';
    public static array $variables = [];
    public static array $archive = [];
    public static array $logging = [];
    public static array $aggregation = [];
    public static array $reaggregated = [];
    public static array $objects = [];
    public static array $media = [];
    public static bool $mediaBroken = false;
    public static bool $ems = false;
    public static int $runlevel = KR_READY;
    public static array $compaction = [];
    /** Verfälschte Stunden-/Tageswerte: [Variable][Stufe][Beginn] => Wert, null = fehlt */
    public static array $stored = [];
    public static bool $reaggregateBroken = false;
    /** Ladestromabrechnungen: [Instanz => Konfiguration] */
    public static array $billing = [];
    public static array $idents = [];
    public static array $names = [];
    public static array $parents = [];
    public static array $actions = [];
    public static bool $deleteBroken = false;
    private static int $next = 20000;

    public static array $presentations = [];
    public const PROFILES = ['~Electricity' => ' kWh', 'Test.Leer' => ''];

    public static function reset(): void
    {
        self::$language = 'de';
        self::$runlevel = KR_READY;
        self::$presentations = self::$compaction = self::$stored = self::$billing = self::$names = self::$parents = self::$idents = self::$actions = [];
        self::$reaggregateBroken = false;
        self::$variables = self::$archive = self::$logging = self::$aggregation = [];
        self::$reaggregated = self::$objects = self::$media = [];
        self::$mediaBroken = self::$deleteBroken = self::$ems = false;
    }

    public static function id(): int
    {
        return ++self::$next;
    }

    public static function counter(array $records, int $type = 2): int
    {
        $id = self::id();
        self::$variables[$id] = $type;
        self::$logging[$id] = true;
        self::$aggregation[$id] = 1;
        self::$archive[$id] = [];
        foreach ($records as $r) {
            self::$archive[$id][$r[0]] = $type == 1 ? (int) $r[1] : (float) $r[1];
        }
        ksort(self::$archive[$id]);
        return $id;
    }
}

class IPSModule
{
    public int $InstanceID;
    public int $status = 0;
    public array $fields = [];
    public array $log = [];
    private array $properties = [];
    private array $attributes = [];
    private array $buffers = [];
    private array $references = [];

    public function __construct(int $id)
    {
        $this->InstanceID = $id;
    }

    public function Create()
    {
    }

    public function ApplyChanges()
    {
    }

    public function setProperty(string $name, $value): void
    {
        if (!array_key_exists($name, $this->properties)) {
            throw new \Exception('Eigenschaft fehlt: ' . $name);
        }
        $this->properties[$name] = $value;
    }

    public function Translate($text)
    {
        static $locale = null;
        $locale ??= json_decode(file_get_contents(__DIR__ . '/../ArchivDoktor/locale.json'), true)['translations'];
        return $locale[Mini::$language][$text] ?? $text;
    }

    protected function RegisterPropertyString($n, $v)
    {
        $this->properties[$n] ??= $v;
    }

    public array $timers = [];

    protected function RegisterPropertyBoolean($n, $v)
    {
        $this->properties[$n] ??= $v;
    }

    protected function ReadPropertyBoolean($n)
    {
        return (bool) $this->properties[$n];
    }

    protected function RegisterTimer($n, $interval, $script)
    {
        $this->timers[$n] = $interval;
    }

    protected function SetTimerInterval($n, $interval)
    {
        $this->timers[$n] = $interval;
    }

    protected function RegisterPropertyInteger($n, $v)
    {
        $this->properties[$n] ??= $v;
    }

    protected function RegisterPropertyFloat($n, $v)
    {
        $this->properties[$n] ??= $v;
    }

    protected function ReadPropertyString($n)
    {
        return (string) $this->properties[$n];
    }

    protected function ReadPropertyInteger($n)
    {
        return (int) $this->properties[$n];
    }

    protected function ReadPropertyFloat($n)
    {
        return (float) $this->properties[$n];
    }

    protected function RegisterAttributeBoolean($n, $v)
    {
        $this->attributes[$n] ??= $v;
    }

    protected function RegisterAttributeString($n, $v)
    {
        $this->attributes[$n] ??= $v;
    }

    protected function ReadAttributeBoolean($n)
    {
        return $this->attributes[$n];
    }

    protected function ReadAttributeString($n)
    {
        return $this->attributes[$n];
    }

    protected function WriteAttributeBoolean($n, $v)
    {
        $this->attributes[$n] = $v;
    }

    protected function WriteAttributeString($n, $v)
    {
        $this->attributes[$n] = $v;
    }

    public array $messages = [];

    protected function RegisterMessage($sender, $message)
    {
        $this->messages[$message] = $sender;
    }

    /** Neustart von Symcon ($kernel) oder Neuladen des Moduls: Eigenschaften und Attribute bleiben */
    public function restart(bool $kernel = true): void
    {
        $this->buffers = $this->fields = $this->messages = $this->timers = [];
        Mini::$runlevel = $kernel ? KR_INIT : KR_READY;
        $this->Create();
        $this->ApplyChanges();
        if ($kernel) {
            Mini::$runlevel = KR_READY;
            if (isset($this->messages[IPS_KERNELSTARTED])) {
                $this->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
            }
        }
    }

    protected function ReloadForm()
    {
    }

    protected function SetBuffer($n, $v)
    {
        $this->buffers[$n] = (string) $v;
    }

    protected function GetBuffer($n)
    {
        return $this->buffers[$n] ?? '';
    }

    protected function GetReferenceList()
    {
        return array_keys($this->references);
    }

    protected function RegisterReference($id)
    {
        $this->references[$id] = true;
    }

    protected function UnregisterReference($id)
    {
        unset($this->references[$id]);
    }

    protected function SetStatus($status)
    {
        $this->status = $status;
    }

    protected function UpdateFormField($field, $parameter, $value)
    {
        $this->fields[$field][$parameter] = $value;
    }

    protected function LogMessage($text, $type)
    {
        $this->log[] = $text;
    }

    protected function SendDebug($name, $data, $format)
    {
    }
}

function IPS_GetLibrary($guid)
{
    $library = json_decode(file_get_contents(__DIR__ . '/../library.json'), true);
    return $guid === $library['id'] ? ['Version' => $library['version'], 'Build' => $library['build']] : false;
}

function IPS_GetKernelRunlevel()
{
    return Mini::$runlevel;
}

function IPS_GetInstanceListByModuleID($guid)
{
    if ($guid === '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}') {
        return Mini::$ems ? [4711] : [];
    }
    if ($guid === '{89A71AB6-CA57-4253-90A8-2613323DCF62}') {
        return array_keys(Mini::$billing);
    }
    return [Mini::ARCHIVE_ID];
}

function IPS_GetConfiguration($id)
{
    return json_encode(Mini::$billing[$id]);
}

function IPS_VariableExists($id)
{
    return isset(Mini::$variables[$id]);
}

function IPS_GetVariable($id)
{
    return ['VariableType' => Mini::$variables[$id], 'VariableAction' => 0, 'VariableCustomAction' => Mini::$actions[$id] ?? 0];
}

function IPS_GetVariablePresentation($id)
{
    return Mini::$presentations[$id] ?? ['PRESENTATION' => '{X}', 'SUFFIX' => ''];
}

function IPS_VariableProfileExists($name)
{
    return isset(Mini::PROFILES[$name]);
}

function IPS_GetVariableProfile($name)
{
    return ['Suffix' => Mini::PROFILES[$name]];
}

function AC_GetAggregationVariables($archive, $calculate)
{
    return array_map(function ($id)
    {
        return ['VariableID' => $id, 'AggregationType' => Mini::$aggregation[$id], 'FirstTime' => min(array_keys(Mini::$archive[$id]) ?: [0]), 'LastTime' => max(array_keys(Mini::$archive[$id]) ?: [0]), 'RecordCount' => count(Mini::$archive[$id])];
    }, array_keys(Mini::$variables));
}

function IPS_GetParent($id)
{
    return Mini::$parents[$id] ?? 0;
}

function IPS_GetName($id)
{
    return Mini::$names[$id] ?? 'Var' . $id;
}

function AC_GetLoggingStatus($archive, $id)
{
    return Mini::$logging[$id];
}

function AC_GetAggregationType($archive, $id)
{
    return Mini::$aggregation[$id];
}

function AC_GetCompaction($archive, $id)
{
    return Mini::$compaction[$id] ?? [];
}

function AC_GetLoggedValues($archive, $id, $from, $to, $limit)
{
    $rows = [];
    foreach (array_reverse(Mini::$archive[$id], true) as $ts => $value) {
        if ($ts >= $from && $ts <= $to) {
            $rows[] = ['TimeStamp' => $ts, 'Value' => $value, 'Duration' => 0];
            if (count($rows) >= ($limit > 0 ? min($limit, 10000) : 10000)) {
                break;
            }
        }
    }
    return $rows;
}

function AC_AddLoggedValues($archive, $id, $rows)
{
    foreach ($rows as $row) {
        if (array_keys($row) !== ['TimeStamp', 'Value'] || is_int($row['Value']) !== (Mini::$variables[$id] == 1)) {
            throw new \Exception('invalid fields');
        }
        Mini::$archive[$id][$row['TimeStamp']] = $row['Value'];
    }
    ksort(Mini::$archive[$id]);
    return true;
}

function AC_DeleteVariableData($archive, $id, $from, $to)
{
    if (Mini::$deleteBroken) {
        return false;
    }
    $n = 0;
    foreach (array_keys(Mini::$archive[$id]) as $ts) {
        if ($ts >= $from && $ts <= $to) {
            unset(Mini::$archive[$id][$ts]);
            $n++;
        }
    }
    return $n;
}

/** Bewusst schlicht gerechnet: jeder Abschnitt für sich, nicht wie im Modul mitlaufend */
function AC_GetAggregatedValues($archive, $id, $level, $from, $to, $limit)
{
    $rows = [];
    $records = Mini::$archive[$id];
    if (count($records) == 0) {
        return [];
    }
    $first = array_key_first($records);
    $begin = $level == 1 ? mktime(0, 0, 0, (int) date('n', $from), (int) date('j', $from), (int) date('Y', $from)) : $from - $from % 3600;
    for (; $begin <= min($to, time()); $begin = $end) {
        $end = $level == 1 ? strtotime('tomorrow', $begin) : $begin + 3600;
        if ($begin < $from || $end <= $first) {
            continue;
        }
        $value = null;
        $since = $begin;
        $sum = 0.0;
        foreach ($records as $ts => $v) {
            if ($ts >= $end) {
                break;
            }
            if ($ts >= $begin) {
                if (Mini::$aggregation[$id] == 1) {
                    $sum += $value === null ? 0 : max(0, $v - $value);
                } else {
                    $sum += ($value ?? 0) * ($ts - $since);
                    $since = $ts;
                }
            }
            $value = $v;
        }
        $avg = Mini::$aggregation[$id] == 1 ? $sum : ($sum + $value * ($end - $since)) / ($end - $begin);
        if (array_key_exists($begin, Mini::$stored[$id][$level] ?? [])) {
            $avg = Mini::$stored[$id][$level][$begin];
        }
        if ($avg !== null) {
            $rows[] = ['TimeStamp' => $begin, 'Avg' => $avg];
        }
    }
    return array_reverse($rows);
}

function AC_GetCounterIgnoreZeros($archive, $id)
{
    return false;
}

function AC_ReAggregateVariable($archive, $id)
{
    if (Mini::$reaggregateBroken) {
        return false;
    }
    unset(Mini::$stored[$id]);
    Mini::$reaggregated[] = $id;
    return true;
}

function IPS_CreateMedia($type)
{
    $id = Mini::id();
    Mini::$objects[$id] = ['ObjectType' => 5, 'ObjectIdent' => '', 'ObjectInfo' => '', 'ParentID' => 0];
    return $id;
}

function IPS_SetParent($id, $parent)
{
    Mini::$objects[$id]['ParentID'] = $parent;
}

function IPS_SetIdent($id, $ident)
{
    Mini::$objects[$id]['ObjectIdent'] = $ident;
}

function IPS_SetName($id, $name)
{
}

function IPS_SetInfo($id, $info)
{
    Mini::$objects[$id]['ObjectInfo'] = $info;
}

function IPS_SetMediaFile($id, $file, $exists)
{
}

function IPS_SetMediaContent($id, $content)
{
    if (Mini::$mediaBroken) {
        return false;
    }
    Mini::$media[$id] = $content;
    return true;
}

function IPS_GetMediaContent($id)
{
    return Mini::$media[$id] ?? '';
}

function IPS_DeleteMedia($id, $file)
{
    unset(Mini::$objects[$id], Mini::$media[$id]);
}

function IPS_GetObject($id)
{
    return Mini::$objects[$id] ?? ['ObjectType' => 2, 'ObjectIdent' => Mini::$idents[$id] ?? ''];
}

function IPS_GetChildrenIDs($parent)
{
    return array_keys(array_filter(Mini::$objects, function ($o) use ($parent)
    {
        return $o['ParentID'] == $parent;
    }));
}
