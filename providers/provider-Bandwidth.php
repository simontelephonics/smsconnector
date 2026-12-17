<?php

namespace FreePBX\modules\Smsconnector\Provider;

class Bandwidth extends providerBase
{
    // Bandwidth retired legacy API-user Basic auth on 2026-12-02. API calls now
    // carry an OAuth 2.0 Bearer token obtained with the client credentials
    // grant; see https://dev.bandwidth.com/docs/account/credentials/migration
    const TOKEN_URL      = 'https://api.bandwidth.com/api/v1/oauth2/token';
    const MESSAGING_HOST = 'messaging.bandwidth.com';
    // Refresh this many seconds before the token expires.
    const TOKEN_MARGIN   = 10;
    // kvstore id the cached token is kept under, shared by every PHP process.
    const TOKEN_STORE_ID = 'bandwidth_oauth';

    public function __construct()
    {
        parent::__construct();
        $this->name       = _('Bandwidth');
        $this->nameRaw    = 'bandwidth';
        $this->APIUrlInfo = 'https://dev.bandwidth.com/apis/messaging/';
        $this->APIVersion = 'v2.0';

        $this->configInfo = array(
            // Keys kept as api_token/api_secret so existing installs keep their
            // settings; the values must now be OAuth client credentials.
            'api_token' => array(
                'type'      => 'string',
                'label'     => _('Client ID'),
                'help'      => _("Enter the Bandwidth API Client ID (OAuth 2.0 client credentials, created under Account > API Credentials). Legacy API user names no longer work."),
                'default'   => '',
                'required'  => true,
                'placeholder' => _('Enter Client ID'),
            ),
            'api_secret' => array(
                'type'      => 'string',
                'label'     => _('Client Secret'),
                'help'      => _("Enter the Bandwidth API Client Secret. Legacy API user passwords no longer work."),
                'default'   => '',
                'required'  => true,
                'class'     => 'confidential',
                'placeholder' => _('Enter Client Secret'),
            ),
            'account_id' => array(
                'type'      => 'string',
                'label'     => _('Account ID'),
                'help'      => _("Enter the Bandwidth Account ID (7 numbers)"),
                'default'   => '',
                'required'  => true,
                'placeholder' => _('Enter Account ID'),
            ),
            'application_id' => array(
                'type'      => 'string',
                'label'     => _('Application ID'),
                'help'      => _("Enter the Bandwidth Application ID"),
                'default'   => '',
                'required'  => true,
                'placeholder' => _('Enter Application ID'),
            ),
            'callback_user_id' => array(
                'type'      => 'string',
                'label'     => _('Callback User ID'),
                'help'      => _("Enter the Callback User ID (optional)"),
                'default'   => '',
                'required'  => false,
                'placeholder' => _('Enter Callback User ID (optional)'),
            ),
            'callback_password' => array(
                'type'      => 'string',
                'label'     => _('Callback Password'),
                'help'      => _("Enter the Callback Password (optional)"),
                'default'   => '',
                'required'  => false,
                'class'     => 'confidential',
                'placeholder' => _('Enter Callback Password (optional)'),
            )
        );
    }

    public function sendMedia($id, $to, $from, $message = null)
    {
        $req = array(
            'applicationId' => $this->getConfig($this->nameRaw)['application_id'],
            'to'    => array($to),
            'from'  => $from,
            'media' => $this->media_urls($id)
        );
        if ($message) {
            $req['text'] = $message;
        }

        $this->sendBandwidth($req, $id);
        return true;
    }

    public function sendMessage($id, $to, $from, $message = null)
    {
        $req = array(
            'applicationId' => $this->getConfig($this->nameRaw)['application_id'],
            'to'    => array($to),
            'from'  => $from,
            'text'  => $message
        );
        $this->SendBandwidth($req, $id);
        return true;
    }

    private function sendBandwidth($payload, $mid)
    {
        $config = $this->getConfig($this->nameRaw);

        $url = "https://" . self::MESSAGING_HOST . "/api/v2/users/" . $config['account_id'] . "/messages";
        $json = json_encode($payload);

        try {
            $bandwidthResponse = $this->authorizedRequest(function ($authorization) use ($url, $json) {
                $headers = array(
                    "Content-Type" => "application/json",
                    "Authorization" => $authorization
                );
                return \FreePBX::Curl()->requests($url)->post('', $headers, $json, array());
            });
            freepbx_log(FPBX_LOG_INFO, sprintf(_('%s responds: HTTP %s, %s'), $this->nameRaw, $bandwidthResponse->status_code, $bandwidthResponse->body), true);

            if (!$bandwidthResponse->success) {
                throw new \Exception(sprintf(_('HTTP %s, %s'), $bandwidthResponse->status_code, $bandwidthResponse->body));
            }
            $this->setDelivered($mid);
        } catch (\Exception $e) {
            // The adaptor doesn't log provider exceptions; without this a failed
            // token request leaves nothing in freepbx.log.
            freepbx_log(FPBX_LOG_ERROR, sprintf(_('%s: unable to send message %s: %s'), $this->nameRaw, $mid, $e->getMessage()));
            throw new \Exception(_('Unable to send message: ') . $e->getMessage());
        }
    }

    /**
     * Download an inbound MMS attachment. Media URLs come from the webhook
     * body, so the token is only ever sent to Bandwidth's messaging host.
     *
     * @return string|null the file contents, or null if it could not be fetched
     */
    private function fetchMedia($url)
    {
        $parts = parse_url($url);
        if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https'
            || empty($parts['host']) || strtolower($parts['host']) !== self::MESSAGING_HOST) {
            freepbx_log(FPBX_LOG_WARNING, sprintf(_('%s: refusing to fetch media from %s'), $this->nameRaw, $url));
            return null;
        }

        try {
            $response = $this->authorizedRequest(function ($authorization) use ($url) {
                return \FreePBX::Curl()->requests($url)->get('', array("Authorization" => $authorization), array('follow_redirects' => false));
            });
        } catch (\Exception $e) {
            freepbx_log(FPBX_LOG_WARNING, sprintf(_('%s: unable to fetch media %s: %s'), $this->nameRaw, $url, $e->getMessage()));
            return null;
        }
        if (!$response->success) {
            freepbx_log(FPBX_LOG_WARNING, sprintf(_('%s: unable to fetch media %s: HTTP %s'), $this->nameRaw, $url, $response->status_code));
            return null;
        }
        return $response->body;
    }

    /**
     * Run a request with a Bearer token. On a 401 the token is refreshed once
     * and the request retried once; a second 401 is returned as-is.
     *
     * @param callable $request takes the Authorization header value, returns a Requests response
     */
    private function authorizedRequest(callable $request)
    {
        $token = $this->getAccessToken();
        $response = $request('Bearer ' . $token);
        if ($response->status_code != 401) {
            return $response;
        }
        freepbx_log(FPBX_LOG_INFO, sprintf(_('%s: token rejected (HTTP 401), refreshing and retrying once'), $this->nameRaw));
        return $request('Bearer ' . $this->getAccessToken($token));
    }

    /**
     * A valid OAuth access token. Tokens last about an hour, so one is cached
     * in the module's kvstore and shared by every PHP process (webhooks, UCP,
     * the API). An exclusive lock makes concurrent requests share a single
     * refresh instead of each fetching its own token.
     *
     * @param string|null $rejected a token the API just refused with a 401;
     *                              it is replaced even if it has not expired
     */
    private function getAccessToken($rejected = null)
    {
        $config = $this->getConfig($this->nameRaw);
        if (empty($config['api_token']) || empty($config['api_secret'])) {
            throw new \Exception(_('Bandwidth Client ID / Client Secret are not configured'));
        }
        // Changing the credentials in the GUI must not reuse the old client's token.
        $key = 'token_' . sha1($config['api_token'] . ':' . $config['api_secret']);

        $cached = $this->readToken($key, $rejected);
        if ($cached !== null) {
            return $cached;
        }

        $lock = fopen(sys_get_temp_dir() . '/smsconnector-bandwidth-token.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            // Another process may have refreshed while this one waited.
            $cached = $this->readToken($key, $rejected);
            if ($cached !== null) {
                return $cached;
            }

            $headers = array(
                "Authorization" => "Basic " . base64_encode($config['api_token'] . ":" . $config['api_secret']),
                "Content-Type" => "application/x-www-form-urlencoded"
            );
            $response = \FreePBX::Curl()->requests(self::TOKEN_URL)->post('', $headers, 'grant_type=client_credentials', array());
            if (!$response->success) {
                throw new \Exception(sprintf(_('Bandwidth token request failed: HTTP %s, %s'), $response->status_code, substr($response->body, 0, 200)));
            }
            $data = json_decode($response->body, true);
            if (empty($data['access_token'])) {
                throw new \Exception(_('Bandwidth token response missing access_token'));
            }
            $expiresIn = isset($data['expires_in']) ? (int) $data['expires_in'] : 3600;
            $this->FreePBX->Smsconnector->setConfig($key, array(
                'access_token' => $data['access_token'],
                'expires_at'   => time() + $expiresIn,
            ), self::TOKEN_STORE_ID);
            return $data['access_token'];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function readToken($key, $rejected)
    {
        $cached = $this->FreePBX->Smsconnector->getConfig($key, self::TOKEN_STORE_ID);
        if (is_array($cached) && !empty($cached['access_token'])
            && $cached['access_token'] !== $rejected
            && time() < (int) $cached['expires_at'] - self::TOKEN_MARGIN) {
            return $cached['access_token'];
        }
        return null;
    }

    public function callPublic($connector)
    {
        $config = $this->getConfig($this->nameRaw);

        // Check if callback authentication is enabled/expected
        // If it is, check that the user and password match the values coming from bandwidth
        if (!empty($config['callback_user_id']) && !empty($config['callback_password'])) {
            
            $user = (empty($_SERVER['PHP_AUTH_USER'])) ? '' : $_SERVER['PHP_AUTH_USER'];
            $password = (empty($_SERVER['PHP_AUTH_PW'])) ? '' : $_SERVER['PHP_AUTH_PW'];
            
            if (!$user || !$password || $user !== $config['callback_user_id'] || $password !== $config['callback_password']) {
                freepbx_log(FPBX_LOG_INFO, sprintf(_('Callback authentication failed for %s'), $this->nameRaw));
                freepbx_log(FPBX_LOG_INFO, sprintf(_('From Bandwidth. User: %s'), $user));
                return 401;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] !== "POST") {
            return 405;
        }

        $postdata = file_get_contents("php://input");
        $sms      = json_decode($postdata)[0];

        freepbx_log(FPBX_LOG_INFO, sprintf(_('Webhook (%s) in: %s'), $this->nameRaw, print_r($postdata, true)));

        if (empty($sms)) {
            return 403;
        }

        if (isset($sms)) {
            if (isset($sms->type) && ($sms->type == 'message-received')) {

                $from = ltrim($sms->message->from, '+'); // strip + if exists
                $to   = ltrim($sms->to, '+'); // The sms->to will always just be one number, but if we wanted to support group messaging we'd need to look at sms->message->to which holds an array of all numbers in the convo
                $text = $sms->message->text ?? '';
                $emid = $sms->message->id;

                try {
                    $msgid = $connector->getMessage($to, $from, '', $text, null, null, $emid);
                } catch (\Exception $e) {
                    throw new \Exception(sprintf(_('Unable to get message: %s'), $e->getMessage())); 
                }

                if (isset($sms->message->media[0])) {
                    foreach ($sms->message->media as $media) {
                        $purl = parse_url($media);
                        $name = $msgid . basename($purl['path']);
                        $path_parts = pathinfo($purl['path']);
                        $ext = strtolower($path_parts['extension'] ?? '');

                        // SMIL is MMS layout markup, not something to show the
                        // user, so skip it before spending a download on it.
                        // Depending on the sending phone it arrives as *.smil
                        // or as smil.xml.
                        if ($ext === 'smil' || strtolower(basename($purl['path'])) === 'smil.xml') {
                            continue;
                        }

                        $img = $this->fetchMedia($media);
                        if ($img === null) {
                            continue;
                        }

                        try {
                            $connector->addMedia($msgid, $name, $img);
                        } catch (\Exception $e) {
                            throw new \Exception(sprintf(_('Unable to store MMS media: %s'), $e->getMessage()));
                        }
                    }
                }

                $connector->emitSmsInboundUserEvt($msgid, $to, $from, '', $text, null, 'Smsconnector', $emid);
            } else if (isset($sms->type)) {
                // Likely a callback for delivery status
                // See https://dev.bandwidth.com/docs/messaging/webhooks/
                // These can be disabled when setting up the application within Bandwidth
                // It would be good to support these in the future
                // We still reply with a 202 to appease Bandwidth
                freepbx_log(FPBX_LOG_INFO, sprintf(_('Incoming message of unknown type %s. Contents: %s'), $sms->type, print_r($sms, true)));
            }
        }

        return 202;
    }
}
