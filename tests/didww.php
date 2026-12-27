<?php
// Run: php tests/didww.php (PDO SQLite, DOM, SimpleXML, mbstring; no network).
// For real engine/lock checks, set DIDWW_TEST_MYSQL_SOCKET to a disposable local MariaDB socket (pdo_mysql, test root without a password).
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/didww-fixtures.php';
require __DIR__ . '/../Smsconnector.class.php';
require __DIR__ . '/../adaptor/Smsconnector.class.php';

use FreePBX\modules\Sms\Adaptor\Smsconnector as Adaptor;
use FreePBX\modules\Smsconnector\Provider\DIDWW;

function same($expected, $actual, $label)
{
    if ($expected !== $actual) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function countRows($db, $table) { return (int)$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(); }

$socket = getenv('DIDWW_TEST_MYSQL_SOCKET');
$connect = fixtureConnections($socket);
$db = $connect();
installFixture($db);
$pbx = FreePBX::$pbx = (object)[
    'Database' => $db, 'Sipsettings' => null, 'astman' => new RecordingAmi(),
    'Modules' => new class {
        public $smsplus = false;
        public function checkStatus($module) { return $module === 'smsplus' && $this->smsplus; }
    },
    'Userman' => new class {
        public function getUserByDefaultExtension($ext) { return ['id' => 21]; }
        public function getModuleSettingByID($uid, $module, $key) {
            return $key === 'sipsmsdefaultdid' ? '+15551230000' : $key === 'sipsmsenabled';
        }
    },
    'Config' => new class { public function get_conf_setting($key) { return 'pbx.example.test'; } },
];
$http = FreePBX::$http = new RecordingHttp();
$module = $pbx->Smsconnector = new \FreePBX\modules\Smsconnector($pbx);
$adaptor = new Adaptor();
$adaptor->db = $db;
$adaptor->FreePBX = $pbx;
$adaptor->emoji = new class {
    public function toShort($text) { return str_replace('🍋', ':lemon:', $text); }
};
$pbx->Sms = new class($adaptor) {
    private $adaptor;
    public function __construct($adaptor) { $this->adaptor = $adaptor; }
    public function getDIDs($uid) { return ['+15551230000']; }
    public function getAdaptor($did) { return $did === '+15551230000' ? $this->adaptor : null; }
};
$uuid = '550e8400-e29b-41d4-a716-446655440000';
$did = '+15551230000';
$to = '15551234567';
$text = "Zażółć 🍋\n\"0\"";

$settings = ['username' => 'trunk', 'password' => 'test-only:&"%%__NAMERAW__%%', 'inbound_token' => 'fixture-only-token'];
$info = $module->getProvider('didww');
same(DIDWW::class, get_class($info['class']), 'auto-discovery');
same('https://pbx.example.test/smsconn/provider.php?provider=didww', $info['webhook'], 'generated HTTPS endpoint');
foreach (array_keys($settings) as $key) {
    $module->setProviderConfig('didww', array_merge($settings, [$key => '']));
    same(false, $info['class']->isAvailable(), 'required setting ' . $key);
}
$module->updateProviders(['didww' => $settings]);
same(true, isset($module->getAvailableProviders()['didww']), 'selectable provider');
(function () use ($info, $settings) {
    define('FREEPBX_IS_AUTH', true);
    $password = $settings['password'];
    $settings = ['didww' => ['info' => $info, 'value' => $settings]];
    ob_start();
    include __DIR__ . '/../views/settings.php';
    $html = ob_get_clean();
    $doc = new DOMDocument();
    $doc->loadHTML($html);
    foreach (['username' => 'text', 'password' => 'password', 'inbound_token' => 'password'] as $name => $type) {
        $input = $doc->getElementById('didww-' . $name);
        same($type, $input->getAttribute('type'), 'input type');
        same('providers[didww][' . $name . ']', $input->getAttribute('name'), 'form binding');
    }
    same($password, $doc->getElementById('didww-password')->getAttribute('value'), 'HTML value round trip');
})();
echo "PASS discovery, required settings and masked form\n";

$send = static function ($msg) use ($adaptor, $to, $did) {
    return $adaptor->sendMessage('+' . $to, $did, '', $msg, null, null, 'local-ref');
};
$http->response = (object)['status_code' => 201, 'body' => json_encode(['data' => ['type' => 'outbound_messages', 'id' => $uuid]])];
same(['id' => 71, 'status' => true, 'emid' => 'local-ref'], $send($text), 'acceptance, not delivery');
same('https://sms-out.didww.com/outbound_messages', $http->url, 'fixed trunk endpoint');
list($path, $headers, $payload, $options) = $http->posts[0];
same('', $path, 'session POST');
same('application/vnd.api+json', $headers['Content-Type'], 'media type');
same('Basic ' . base64_encode('trunk:' . $settings['password']), $headers['Authorization'], 'trunk authentication');
same(false, $options['follow_redirects'], 'no credential forwarding');
same(['data' => ['type' => 'outbound_messages', 'attributes' => [
    'source' => '15551230000', 'destination' => $to, 'content' => $text,
]]], $payload, 'Unicode JSON:API body');

foreach ([['+4792550123', '+4792550123'], ['2025550198', '12025550198'], ['+12025550198', '12025550198']] as list($input, $thread)) {
    same(true, $adaptor->sendMessage($input, $did, '', $text)['status'], 'adaptor routed');
    same($thread, $adaptor->storedTo, 'stored destination');
    same(ltrim($thread, '+'), end($http->posts)[2]['data']['attributes']['destination'], 'adaptor destination');
}
foreach ([['+4792550123', '+4792550123'], ['2025550198', '12025550198'], ['15551230000++4792550123', '+4792550123'],
    ['+15551230000+2025550198', '12025550198']] as list($input, $thread)) {
    same(true, $module->processOutboundSip($input, '101', $text), 'permitted SIP send');
    same($thread, $adaptor->storedTo, 'stored SIP destination');
    same(ltrim($thread, '+'), end($http->posts)[2]['data']['attributes']['destination'], 'SIP trunk destination');
}
$count = count($http->posts);
same(false, $module->processOutboundSip('15551230001++4792550123', '101', $text), 'unassigned SIP sender');
same($count, count($http->posts), 'no dispatch from unassigned sender');
$dialplan = new class {
    public $routes = [];
    public function add($context, $pattern, $label, $action) { $this->routes[$pattern][] = get_class($action); }
};
$adaptor->dialPlanHooks($dialplan, 'asterisk', 1);
same(['ext_NoOp', 'ext_AGI', 'ext_Hangup'], $dialplan->routes['_+X.'], 'international SIP dialplan');
same($dialplan->routes['_X.'], $dialplan->routes['_+X.'], 'domestic SIP dialplan preserved');
echo "PASS explicit international and domestic destinations through adaptor and SIP\n";

foreach ([[401, 'private-response'], [429, ''], [503, ''], [302, ''], [200, '{}'], [201, '{'],
    [201, '{"data":{"type":"outbound_messages"}}'], [201, '{"data":{"type":"outbound_messages","id":[]}}'],
    [201, '{"data":{"type":"outbound_messages","id":"invalid"}}']] as list($status, $body)) {
    $http->response = (object)['status_code' => $status, 'body' => $body];
    $result = $send($text);
    same(false, $result['status'], 'non-acceptance ' . $status);
    same(true, strpos($result['message'], (string)$status) !== false, 'safe HTTP status for caller');
    same(false, strpos($result['message'], 'private-response'), 'no upstream body in error');
}
$http->response = new RuntimeException('private transport diagnostic');
$count = count($http->posts);
$result = $send($text);
same(false, $result['status'], 'timeout');
same(true, strpos($result['message'], 'unknown') !== false, 'ambiguous outcome distinguished');
same(false, strpos($result['message'], 'private'), 'no transport diagnostic in error');
same($count + 1, count($http->posts), 'no automatic resend');
same(71, $result['id'], 'local ID on failure');
same('local-ref', $result['emid'], 'caller reference on failure');
$count = count($http->posts);
foreach (['', "\xff"] as $invalid) { same(false, $send($invalid)['status'], 'invalid text'); }
same(false, $adaptor->sendMessage('no-number', $did, '', $text)['status'], 'invalid destination');
$module->setProviderConfig('didww', array_merge($settings, ['password' => '']));
same(false, $send($text)['status'], 'removed credentials');
$module->setProviderConfig('didww', $settings);
$result = $adaptor->sendMedia($to, $did, '', 'caption', ['photo'], null, null, 'media-ref');
same(false, $result['status'], 'MMS rejected');
same(72, $result['id'], 'stored media ID preserved');
same(true, strpos($result['message'], 'MMS') !== false, 'MMS error actionable');
same($count, count($http->posts), 'no transport for invalid data or media');
echo "PASS outbound request, rejection, uncertain acceptance and unsupported MMS\n";

$legacy = new class {
    public $throw = false;
    public function sendMessage(...$args) { if ($this->throw) { throw new DomainException('legacy'); } }
    public function sendMedia(...$args) { return false; }
};
$module->providers['other'] = ['class' => $legacy];
same(true, $adaptor->sendMessage($to, '15551230001', '', 'legacy')['status'], 'legacy void preserved');
same(true, $adaptor->sendMedia($to, '15551230001', '', 'legacy')['status'], 'legacy false preserved');
$legacy->throw = true;
try {
    $adaptor->sendMessage($to, '15551230001', '', 'legacy');
    throw new RuntimeException('legacy exception swallowed');
} catch (DomainException $e) { same('legacy', $e->getMessage(), 'legacy exception unchanged'); }
$adaptor->storeFailure = true;
try {
    $send($text);
    throw new RuntimeException('parent storage exception swallowed');
} catch (Exception $e) { same('Unable to store message: storage unavailable', $e->getMessage(), 'parent exception unchanged'); }
$adaptor->storeFailure = false;
echo "PASS legacy and parent adaptor behavior\n";

$unbound = $adaptor;
$other = $adaptor->forInboundProvider('other');
$adaptor = $adaptor->forInboundProvider('didww');
// Exercise the shared storage/notification boundary before the parent or any hooks run.
foreach ([[$other, $did], [$adaptor, '15551230001'], [$unbound, $did]] as list($scoped, $foreignDid)) {
    foreach (['storage', 'event'] as $operation) {
        try {
            if ($operation === 'storage') {
                $scoped->getMessage($foreignDid, 'sender', '', 'fixture');
            } else {
                $scoped->emitSmsInboundUserEvt(1, $foreignDid, 'sender', '', 'fixture', null, 'Smsconnector', null);
            }
        } catch (RuntimeException $e) {
            same('Destination does not belong to this SMS provider', $e->getMessage(), 'ownership denial');
            continue;
        }
        throw new RuntimeException('Unexpected cross-provider or unbound access');
    }
}
same(0, countRows($db, 'sms_messages'), 'no parent write across providers');
same(0, countRows($db, 'legacy_events'), 'no parent event across providers');
$db->beginTransaction();
$id = $other->getMessage('+15551230001', 'sender', '', 'fixture');
$other->emitSmsInboundUserEvt($id, '+15551230001', 'sender', '', 'fixture', null, 'Smsconnector', null);
same('15551230001', json_decode($db->query('SELECT args FROM sms_messages')->fetchColumn(), true)[0], 'legacy storage uses assigned spelling');
same('15551230001', json_decode($db->query('SELECT args FROM legacy_events')->fetchColumn(), true)[1], 'legacy event uses assigned spelling');
$db->exec("INSERT INTO sms_dids VALUES (4, '15551230000'); INSERT INTO smsconnector_relations VALUES (4, 'other')");
same(null, $other->inboundRoute($did), 'ambiguous local DID denied');
same(null, $adaptor->inboundRoute($did), 'ambiguous DIDWW DID denied');
$db->rollBack();
echo "PASS provider-bound inbound storage and event routing\n";

$in = new class extends DIDWW {
    public $body;
    public $reads = 0;
    protected function readBody() { $this->reads++; return $this->body; }
};
$server = ['REQUEST_METHOD' => 'POST', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json; charset=utf-8',
    'HTTP_X_DIDWW_TOKEN' => $settings['inbound_token']];
$fixture = ['id' => $uuid, 'source' => 'BANK', 'destination' => '15551230000', 'text_b64' => base64_encode($text)];
$in->body = json_encode($fixture);
foreach ([['REQUEST_METHOD', 'GET', 405], ['HTTPS', 'off', 403], ['HTTP_X_DIDWW_TOKEN', '', 403],
    ['HTTP_X_DIDWW_TOKEN', 'wrong', 403], ['CONTENT_TYPE', 'text/plain', 415]] as list($key, $value, $expected)) {
    $_SERVER = array_merge($server, [$key => $value]);
    same($expected, $in->callPublic($adaptor), 'request gate ' . $key);
}
same(0, $in->reads, 'gate before body read');
$_SERVER = $server;
$module->setProviderConfig('didww', array_merge($settings, ['inbound_token' => '']));
same(403, $in->callPublic($adaptor), 'fail closed if the token is unset');
$module->setProviderConfig('didww', $settings);
foreach (['{', 'null', '[]', '{}'] as $invalid) {
    $in->body = $invalid;
    same(400, $in->callPublic($adaptor), 'invalid JSON/envelope');
}
foreach ([['id', '123'], ['source', "bad\nsource"], ['destination', []], ['text_b64', '@'],
    ['text_b64', ''], ['text_b64', base64_encode("\xff")], ['text_b64', base64_encode(str_repeat('a', 65537))]] as list($key, $value)) {
    $in->body = json_encode(array_merge($fixture, [$key => $value]));
    same(400, $in->callPublic($adaptor), 'invalid field ' . $key);
}
$in->body = str_repeat('x', DIDWW::MAX_BODY + 1);
same(413, $in->callPublic($adaptor), 'oversized envelope');
foreach (['15551230001', '15551230002', '15551230999'] as $wrongDid) {
    $in->body = json_encode(array_merge($fixture, ['destination' => $wrongDid]));
    same(404, $in->callPublic($adaptor), 'wrong provider/unassigned/unknown');
}
foreach (['sms_messages', 'legacy_events', 'smsconnector_didww_receipts'] as $table) {
    same(0, countRows($db, $table), 'no invalid callback writes ' . $table);
}
echo "PASS callback authentication, validation and routing isolation\n";

$in->body = json_encode($fixture);
$receiptAttempts = 0;
if ($socket) {
    $db->exec('SET @claim_attempts = 0');
    $db->exec('CREATE TRIGGER observe_claim BEFORE INSERT ON smsconnector_didww_receipts
        FOR EACH ROW SET @claim_attempts = @claim_attempts + 1');
    $changeEngine = static function ($table, $engine) use ($db) { $db->exec("ALTER TABLE $table ENGINE=$engine"); };
} else {
    $db->sqliteCreateFunction('count_claim', static function () use (&$receiptAttempts) { return ++$receiptAttempts; }, 0);
    $db->exec('CREATE TEMP TRIGGER observe_claim BEFORE INSERT ON smsconnector_didww_receipts BEGIN SELECT count_claim(); END');
    $changeEngine = static function ($table, $engine) use ($db) {
        $db->prepare('UPDATE information_schema.TABLES SET ENGINE = ? WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?')
            ->execute([$engine, $table]);
    };
}
foreach (['sms_messages', 'smsconnector_didww_receipts'] as $table) {
    $changeEngine($table, 'MyISAM');
    same(503, $in->callPublic($adaptor), 'nontransactional ' . $table);
    $changeEngine($table, 'InnoDB');
}
$pbx->Modules->smsplus = true;
$pbx->Smsplus = new class {
    public function getObject() { return $this; }
    public function getDBTableSmsBlock($source) { return ['status' => true, 'db_table' => 'sms_block_fixture']; }
};
same(503, $in->callPublic($adaptor), 'unverified SMS Plus storage');
$db->exec($socket ? 'CREATE TABLE sms_block_fixture (id INT) ENGINE=MyISAM' :
    "INSERT INTO information_schema.TABLES VALUES ('asterisk', 'sms_block_fixture', 'MyISAM')");
same(503, $in->callPublic($adaptor), 'nontransactional SMS Plus storage');
$pbx->Modules->smsplus = false;
same(0, $socket ? (int)$db->query('SELECT @claim_attempts')->fetchColumn() : $receiptAttempts, 'no claim attempted without transactional storage');
same(0, countRows($db, 'sms_messages'), 'no message on preflight failure');
$db->exec('DROP TRIGGER observe_claim');
echo "PASS storage engine preflight before any write\n";

$adaptor->storeFailure = true;
same(503, $in->callPublic($adaptor), 'failed storage is retryable');
same(0, countRows($db, 'sms_messages'), 'message rolled back with receipt');
same(0, countRows($db, 'smsconnector_didww_receipts'), 'failed receipt rolled back');
$adaptor->storeFailure = false;
foreach ([['Response' => 'Error'], null, [], false] as $failure) {
    $pbx->astman->response = $failure;
    same(503, $in->callPublic($adaptor), 'missing AMI acknowledgement is retryable');
    same(0, (int)$db->query('SELECT notified FROM smsconnector_didww_receipts')->fetchColumn(), 'pending receipt');
    same(1, countRows($db, 'sms_messages'), 'storage checkpoint committed separately');
    same([], $pbx->astman->events, 'no acknowledged event');
}
$pbx->astman->response = ['Response' => 'Success'];
$in->body = json_encode(array_merge($fixture, ['text_b64' => base64_encode('different text')]));
same(409, $in->callPublic($adaptor), 'conflicting replay cannot replace pending message');
$in->body = json_encode($fixture);
same(204, $in->callPublic($adaptor), 'retry resumes notification');
same(204, $in->callPublic($adaptor), 'completed repeat acknowledged');
same(1, countRows($db, 'sms_messages'), 'one stored message');
same(1, count($pbx->astman->events), 'one acknowledged event');
$args = [$did, 'BANK', '', $text, null, 'Smsconnector', $uuid];
same($args, json_decode($db->query('SELECT args FROM sms_messages')->fetchColumn(), true), 'storage uses assigned DID and UUID');
list($name, $evt) = $pbx->astman->events[0];
same('sms-inbound', $name, 'FreePBX event');
same((int)$db->query('SELECT id FROM sms_messages')->fetchColumn(), (int)$evt['id'], 'local message ID');
same(true, is_int($evt['time']) && $evt['time'] > 0, 'event timestamp');
same(1, (int)$evt['didid'], 'assigned DID ID');
unset($evt['id'], $evt['time'], $evt['didid']);
same(['to' => $did, 'from' => 'BANK', 'cnam' => '', 'message' => json_encode($text), 'adaptor' => 'Smsconnector',
    'emid' => $uuid, 'threadid' => sha1($did . 'BANK')], $evt, 'AMI event payload');
echo "PASS transactional storage and retry after notification failure\n";

// Force a duplicate callback on a second connection while the first holds the storage lock.
$second = clone $adaptor;
$second->db = $connect();
$in->body = json_encode(array_merge($fixture, ['id' => '550e8400-e29b-41d4-a716-446655440001', 'source' => '+15551234567']));
$overlap = null;
$adaptor->duringStore = static function () use ($in, $second, &$overlap) { $overlap = $in->callPublic($second); };
same(204, $in->callPublic($adaptor), 'winning callback');
same(503, $overlap, 'busy loser not falsely acknowledged');
same(204, $in->callPublic($second), 'contender retry acknowledged');
same(2, countRows($db, 'sms_messages'), 'one message per UUID despite overlap');
same(2, count($pbx->astman->events), 'one event per UUID despite overlap');
echo "PASS overlapping callbacks on independent database connections\n";

$adaptor->duringStore = null;
foreach ([[str_repeat('a', 1600), 204], [str_repeat('a', 1601), 413], [str_repeat('ż', 1600), 204],
    [str_repeat('a', 1593) . '🍋', 204], [str_repeat('a', 1594) . '🍋', 413]] as $i => list($body, $status)) {
    $id = sprintf('550e8400-e29b-41d4-a716-%012d', 10 + $i);
    $in->body = json_encode(array_merge($fixture, ['id' => $id, 'text_b64' => base64_encode($body)]));
    $before = countRows($db, 'sms_messages');
    same($status, $in->callPublic($adaptor), 'storage character boundary ' . $i);
    $after = $before + ($status === 204 ? 1 : 0);
    same($after, countRows($db, 'sms_messages'), 'no oversized row');
    same($after, countRows($db, 'smsconnector_didww_receipts'), 'no oversized receipt');
    same($after, count($pbx->astman->events), 'no oversized notification');
    if ($status === 204) {
        same($adaptor->emoji->toShort($body), $db->query('SELECT body FROM sms_messages ORDER BY id DESC LIMIT 1')->fetchColumn(), 'lossless stored form');
    }
}
echo "PASS 1600-character storage boundary after emoji conversion\n";

$in->body = json_encode(array_merge($fixture, ['id' => '550e8400-e29b-41d4-a716-446655440099', 'source' => '4792550123']));
same(204, $in->callPublic($adaptor), 'numeric international sender from DIDWW');
$stored = json_decode($db->query('SELECT args FROM sms_messages ORDER BY id DESC LIMIT 1')->fetchColumn(), true);
$from = $stored[1];
same('+4792550123', $from, 'thread keeps international intent');
same($from, end($pbx->astman->events)[1]['from'], 'notification uses stored sender');
$http->response = (object)['status_code' => 201, 'body' => json_encode(['data' => ['type' => 'outbound_messages', 'id' => $uuid]])];
same(true, $module->processOutboundSip($did . '+' . $from, '101', 'reply'), 'reply via stored address');
same('4792550123', end($http->posts)[2]['data']['attributes']['destination'], 'reply to original sender');
same($from, $unbound->storedTo, 'reply stays in the same thread');
echo "PASS reply to DIDWW international sender from stored conversation\n";
