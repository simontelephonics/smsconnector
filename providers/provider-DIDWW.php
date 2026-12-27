<?php
namespace FreePBX\modules\Smsconnector\Provider;

use FreePBX\modules\Smsconnector\SmsNumber;

require_once __DIR__ . '/../SmsNumber.php';
require_once __DIR__ . '/DidwwInbox.php';

class DIDWW extends providerBase
{
    const OUTBOUND_URL = 'https://sms-out.didww.com/outbound_messages';
    const UUID = '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD';
    const DID = '/^\+?[1-9][0-9]{1,14}$/D';
    const MAX_BODY = 131072; // JSON envelope for up to 64 KiB of Base64-encoded SMS text

    public function __construct()
    {
        parent::__construct();
        $this->name = 'DIDWW';
        $this->nameRaw = 'didww';
        $this->APIUrlInfo = 'https://doc.didww.com/sms/index.html';
        $this->configInfo = [
            'username' => [
                'type' => 'string', 'required' => true, 'default' => '',
                'label' => _('HTTP OUT username'),
                'help' => _('Use the credentials of the DIDWW HTTP OUT trunk, not your DIDWW account.'),
            ],
            'password' => [
                'type' => 'password', 'required' => true, 'default' => '',
                'label' => _('HTTP OUT password'),
                'help' => _('Enter the password of the same HTTP OUT trunk.'),
            ],
            'inbound_token' => [
                'type' => 'password', 'required' => true, 'default' => '',
                'label' => _('HTTP IN token'),
                'help' => _('Set a separate random secret here and in the X-DIDWW-Token header of the HTTP IN trunk. Assigning the trunk may not activate inbound SMS. Ask DIDWW Support via live chat to confirm that your number can receive SMS before testing.'),
            ],
        ];
    }

    public function sendMedia($id, $to, $from, $message = null)
    {
        throw new ProviderSendException(_('DIDWW supports text SMS only; no MMS was sent.'));
    }

    public function sendMessage($id, $to, $from, $message = null)
    {
        if (!is_string($to) || !preg_match(self::DID, $to) ||
            !is_string($from) || !preg_match(self::DID, $from) ||
            !is_string($message) || $message === '' || !preg_match('//u', $message)) {
            throw new ProviderSendException(_('DIDWW requires international numbers and nonempty UTF-8 text.'));
        }

        $config = $this->getConfig($this->nameRaw);
        if (($config['username'] ?? '') === '' || ($config['password'] ?? '') === '') {
            throw new ProviderSendException(_('DIDWW HTTP OUT trunk credentials are missing.'));
        }
        $headers = [
            'Content-Type' => 'application/vnd.api+json',
            'Authorization' => 'Basic ' . base64_encode($config['username'] . ':' . $config['password']),
        ];
        $body = json_encode(['data' => ['type' => 'outbound_messages', 'attributes' => [
            'source' => ltrim($from, '+'), 'destination' => ltrim($to, '+'), 'content' => $message,
        ]]]);
        try {
            $session = \FreePBX::Curl()->requests(self::OUTBOUND_URL);
            $response = $session->post('', $headers, $body, ['follow_redirects' => false, 'timeout' => 10]);
        } catch (\Exception $e) {
            throw new ProviderSendException(_('DIDWW acceptance is unknown. Check the trunk log before resending.'));
        }

        $status = (int) $response->status_code;
        if ($status >= 400 && $status < 500) {
            throw new ProviderSendException(sprintf(_('DIDWW rejected the message (HTTP %d).'), $status));
        }
        $data = json_decode($response->body, true)['data'] ?? null;
        if ($status !== 201 || ($data['type'] ?? null) !== 'outbound_messages' ||
            !is_string($data['id'] ?? null) || !preg_match(self::UUID, $data['id'])) {
            throw new ProviderSendException(sprintf(_('DIDWW acceptance is unknown (HTTP %d). Check the trunk log before resending.'), $status));
        }
        return true;
    }

    public function callPublic($connector)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return 405;
        }
        // TLS offload must set HTTPS at the trusted web server, not via a client header.
        if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
            return 403;
        }
        $token = $this->getConfig($this->nameRaw)['inbound_token'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals($token, $_SERVER['HTTP_X_DIDWW_TOKEN'] ?? '')) {
            return 403;
        }
        $type = explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0];
        if (strcasecmp(trim($type), 'application/json') !== 0) {
            return 415;
        }
        $body = $this->readBody();
        if ($body === false) {
            return 503;
        }
        if (strlen($body) > self::MAX_BODY) {
            return 413;
        }
        $sms = json_decode($body, true);
        if (!is_string($sms['id'] ?? null) || !preg_match(self::UUID, $sms['id']) ||
            !is_string($sms['destination'] ?? null) || !preg_match(self::DID, $sms['destination']) ||
            !is_string($sms['source'] ?? null) || !preg_match('/^(?:\+?[0-9]{1,15}|[A-Za-z0-9][A-Za-z0-9 ._-]{0,10})$/D', $sms['source']) ||
            !is_string($sms['text_b64'] ?? null)) {
            return 400;
        }
        $text = base64_decode($sms['text_b64'], true);
        if ($text === false || $text === '' || strlen($text) > 65536 ||
            base64_encode($text) !== $sms['text_b64'] || !preg_match('//u', $text)) {
            return 400;
        }

        try {
            $inbox = new DidwwInbox($connector);
            return $inbox->receive(strtolower($sms['id']), ltrim($sms['destination'], '+'),
                SmsNumber::internationalThreadAddress($sms['source']), $text);
        } catch (\Throwable $e) {
            // The public dispatcher logs the status; driver/hook exceptions can contain private text.
            return 503;
        }
    }

    protected function readBody()
    {
        return file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
    }
}
