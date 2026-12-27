<?php
namespace FreePBX\modules\Sms\Adaptor;
use PDO;
use FreePBX\modules\Smsconnector\SmsNumber;
use FreePBX\modules\Smsconnector\Provider\ProviderSendException;

require_once __DIR__ . '/../SmsNumber.php';

class Smsconnector extends \FreePBX\modules\Sms\AdaptorBase {
    // Properties to be set by parent constructor - fix for PHP8
    public $db;
    public $FreePBX;
    public $emoji;
    private $inboundProvider;

    /**
     * Extend AdaptorBase send/receive methods with our specific cases
     */

    public function sendMedia($to,$from,$cnam,$message=null,$files=array(),$time=null,$adaptor=null,$emid=null,$chatId='')
    {
        $message ??= ''; // string is expected, so don't allow a null

        // Store in database
        $retval = array();
        try 
        {
            $retval['id'] = parent::sendMedia($to, $from, $cnam, $message, $files, $time, 'Smsconnector', $emid, $chatId);
            $retval['status'] = true;
        } 
        catch (\Exception $e) 
        {
            throw new \Exception('Unable to store media: '.$e->getmessage());
        }
        
        return $this->dispatch('sendMedia', $retval, $to, $from, $message, $emid);
    }

    public function sendMessage($to,$from,$cnam,$message,$time=null,$adaptor=null,$emid=null,$chatId='')
    {
        $message ??= ''; // string is expected, so don't allow a null

        $to = SmsNumber::internationalThreadAddress(SmsNumber::expandDomestic($to));

        // Store in database
        $retval = array();
        try 
        {
            $retval['id'] = parent::sendMessage($to, $from, $cnam, $message, $time, 'Smsconnector', $emid, $chatId);
            $retval['status'] = true;
        } 
        catch (\Exception $e) 
        {
            throw new \Exception('Unable to store message: '.$e->getMessage());
        }

        $providerTo = preg_match('/^\+[0-9]+$/D', $to) ? substr($to, 1) : $to;
        return $this->dispatch('sendMessage', $retval, $providerTo, $from, $message, $emid);
    }

    private function dispatch($method, $retval, $to, $from, $message, $emid)
    {
        $provider = $this->FreePBX->Smsconnector->getProvider($this->lookUpProvider($from));
        if (!empty($provider['class']))
        {
            try
            {
                $provider['class']->$method($retval['id'], $to, $from, $message);
            }
            catch (ProviderSendException $e)
            {
                $retval['status'] = false;
                $retval['message'] = $e->getMessage();
            }
        }
        $retval['emid'] = $emid;
        return $retval;
    }

    public function forInboundProvider($provider)
    {
        $connector = clone $this;
        $connector->inboundProvider = $provider;
        return $connector;
    }

    public function inboundRoute($to)
    {
        if ($this->inboundProvider === null) {
            return null;
        }
        $alternate = $to;
        if (preg_match('/^\+?[0-9]+$/D', $to)) {
            $alternate = $to[0] === '+' ? substr($to, 1) : '+' . $to;
        }
        $stmt = $this->db->prepare('SELECT d.id, d.did, r.providerid, EXISTS (
                SELECT 1 FROM sms_routing rt WHERE rt.didid = d.id AND rt.did = d.did
                AND rt.adaptor = ? AND rt.uid IS NOT NULL
            ) AS assigned FROM sms_dids d LEFT JOIN smsconnector_relations r ON r.didid = d.id
            WHERE d.did IN (?, ?)');
        $stmt->execute(['Smsconnector', (string)$to, (string)$alternate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 && $rows[0]['providerid'] === $this->inboundProvider ? $rows[0] : null;
    }

    private function inboundDid($to)
    {
        $route = $this->inboundRoute($to);
        if ($route === null) {
            throw new \RuntimeException('Destination does not belong to this SMS provider');
        }
        return $route['did'];
    }

    public function getMessage($to,$from,$cnam,$message,$time=null,$adaptor=null,$emid=null)
    {
        return parent::getMessage($this->inboundDid($to), $from, $cnam, $message, $time, 'Smsconnector', $emid);
    }

    public function emitSmsInboundUserEvt($msgid,$to,$from,$cnam,$message,$time,$adaptor,$emid)
    {
        return parent::emitSmsInboundUserEvt($msgid, $this->inboundDid($to), $from, $cnam, $message, $time, $adaptor, $emid);
    }

    public function updateMessageByEMID($emid,$message,$adaptor=null) 
    {
        return parent::updateMessageByEMID($emid, $message, 'Smsconnector');
    }

    /**
	 * Looks up provider info given DID
	 * 
	 * @param string $did 
	 * @return array hash containing provider details
	 */
	private function lookUpProvider($did)
	{
        $sql = 'SELECT providerid FROM smsconnector_relations as r ' .
                'INNER JOIN sms_dids AS d ON r.didid = d.id ' .
                'WHERE d.did = :did';

		$stmt = $this->db->prepare($sql);
		$stmt->bindParam(':did', $did, \PDO::PARAM_STR);
		$stmt->execute();
		$row = $stmt->fetchObject();

        return $row->providerid;
	}

    public function dialPlanHooks(&$ext, $engine, $priority): void
    {
        if ($engine != "asterisk") { return; }
        $section = 'smsconnector-messages';
        foreach (['_X.', '_+X.'] as $p) {
            $ext->add($section, $p, '', new \ext_NoOp('Processing outbound SIP SMS'));
            $ext->add($section, $p, '', new \ext_AGI('sipsmsconn.agi'));
            $ext->add($section, $p, '', new \ext_Hangup);
        }
    }
}
