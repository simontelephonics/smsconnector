<?php
namespace {
    if (PHP_SAPI !== 'cli') { exit; }

    if (!function_exists('_')) {
        function _($text) { return $text; }
    }
    function show_help($text) { return $text; }
    const FPBX_LOG_INFO = 1;
    function freepbx_log(...$args) {}
    class ext_NoOp {}
    class ext_AGI {}
    class ext_Hangup {}
    interface BMO {}
    class FreePBX_Helpers
    {
        private $settings = [];
        public function getConfig($key, $group) { return $this->settings[$group][$key] ?? []; }
        public function setConfig($key, $value, $group) { $this->settings[$group][$key] = $value; }
    }
    class FreePBX
    {
        public static $pbx;
        public static $http;
        public static function create() { return self::$pbx; }
        public static function Curl() { return self::$http; }
    }

    class RecordingHttp
    {
        public $url;
        public $posts = [];
        public $response;
        public function requests($url) { $this->url = $url; return $this; }
        public function post($path, $headers, $body, $options) {
            $this->posts[] = [$path, $headers, json_decode($body, true), $options];
            if ($this->response instanceof \Exception) { throw $this->response; }
            return $this->response;
        }
    }

    class RecordingAmi
    {
        public $response = ['Response' => 'Success'];
        public $events = [];
        public function UserEvent($name, $headers)
        {
            if (($this->response['Response'] ?? null) === 'Success') {
                $this->events[] = [$name, $headers];
            }
            return $this->response;
        }
    }

    function installEngineMetadata(PDO $db)
    {
        $db->sqliteCreateFunction('DATABASE', static function () { return 'asterisk'; }, 0);
        $db->exec("ATTACH DATABASE ':memory:' AS information_schema;
            CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, ENGINE TEXT);
            INSERT INTO information_schema.TABLES VALUES
                ('asterisk', 'sms_messages', 'InnoDB'), ('asterisk', 'smsconnector_didww_receipts', 'InnoDB'),
                ('other_db', 'sms_messages', 'InnoDB')");
    }

    // Each run owns a new schema/file. The optional MariaDB socket is for a disposable test server.
    function fixtureConnections($socket)
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($socket) {
            $dsn = 'mysql:unix_socket=' . $socket . ';charset=utf8mb4';
            $admin = new PDO($dsn, 'root', '', $options);
            $schema = 'didww_test_' . bin2hex(random_bytes(6));
            $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
            register_shutdown_function(static function () use ($admin, $schema) { $admin->exec("DROP DATABASE `$schema`"); });
            return static function () use ($dsn, $options, $schema) {
                $db = new PDO($dsn . ';dbname=' . $schema, 'root', '', $options);
                $db->exec("SET SESSION default_storage_engine = InnoDB, innodb_lock_wait_timeout = 1");
                return $db;
            };
        }
        $file = tempnam(sys_get_temp_dir(), 'didww-test-');
        register_shutdown_function(static function () use ($file) { unlink($file); });
        return static function () use ($file, $options) {
            $db = new PDO('sqlite:' . $file, null, null, $options);
            installEngineMetadata($db);
            $db->exec('PRAGMA busy_timeout = 0');
            return $db;
        };
    }

    function installFixture(PDO $db)
    {
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $auto = $mysql ? 'AUTO_INCREMENT' : '';
        $chars = $mysql ? 'CHAR_LENGTH' : 'length';
        $db->exec("CREATE TABLE sms_routing (didid INTEGER, uid INTEGER, did TEXT, adaptor TEXT);
            CREATE TABLE sms_dids (id INTEGER PRIMARY KEY, did TEXT);
            CREATE TABLE smsconnector_relations (didid INTEGER, providerid TEXT);
            CREATE TABLE sms_messages (id INTEGER PRIMARY KEY $auto, args TEXT, body VARCHAR(1600) CHECK($chars(body) <= 1600));
            CREATE TABLE legacy_events (args TEXT);
            INSERT INTO sms_dids VALUES (1, '+15551230000'), (2, '15551230001'), (3, '15551230002');
            INSERT INTO smsconnector_relations VALUES (1, 'didww'), (2, 'other'), (3, 'didww');
            INSERT INTO sms_routing VALUES (1, 21, '+15551230000', 'Smsconnector'),
                (1, 22, '+15551230000', 'Smsconnector'), (2, 22, '15551230001', 'Smsconnector')");

        // Exercise the receipt definition shipped in the module, not a second schema.
        $xml = simplexml_load_file(__DIR__ . '/../module.xml');
        $tables = $xml->xpath('/module/database/table[@name="smsconnector_didww_receipts"]');
        if (count($tables) !== 1) { throw new RuntimeException('Missing receipt schema'); }
        $columns = [];
        foreach ($tables[0]->field as $field) {
            $type = (string)$field['type'] === 'string' ? 'VARCHAR(' . (int)$field['length'] . ')' : 'INTEGER';
            $columns[] = $field['name'] . ' ' . $type
                . ((string)$field['primaryKey'] === 'true' ? ' PRIMARY KEY' : '')
                . ((string)$field['notnull'] === 'true' ? ' NOT NULL' : '');
        }
        $db->exec('CREATE TABLE smsconnector_didww_receipts (' . implode(', ', $columns) . ')');
    }
}

namespace FreePBX\modules\Sms {
    class AdaptorBase
    {
        public $storeFailure = false;
        public $storedTo;
        public $duringStore;
        public function sendMessage($to, $from, $cnam, $message, $time=null, $adaptor=null, $emid=null, $chatId='') {
            if ($this->storeFailure) { throw new \RuntimeException('storage unavailable'); }
            $this->storedTo = $to;
            return 71;
        }
        public function sendMedia($to, $from, $cnam, $message=null, $files=[], $time=null, $adaptor=null, $emid=null, $chatId='') {
            return 72;
        }
        public function getMessage($to, $from, $cnam, $message, $time=null, $adaptor=null, $emid=null) {
            $this->db->prepare('INSERT INTO sms_messages (args, body) VALUES (?, ?)')
                ->execute([json_encode(func_get_args()), $this->emoji->toShort($message)]);
            $id = $this->db->lastInsertId();
            if ($this->duringStore) { ($this->duringStore)(); }
            if ($this->storeFailure) { throw new \RuntimeException('storage unavailable'); }
            return $id;
        }
        public function emitSmsInboundUserEvt($msgid, $to, $from, $cnam, $message, $time, $adaptor, $emid) {
            $this->db->prepare('INSERT INTO legacy_events VALUES (?)')->execute([json_encode(func_get_args())]);
        }
    }
}
