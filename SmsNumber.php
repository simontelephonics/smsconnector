<?php
namespace FreePBX\modules\Smsconnector;

final class SmsNumber
{
    const DOMESTIC_NANP = '/^[2-9][0-9]{2}[2-9][0-9]{6}$/D';

    public static function expandDomestic($dialed)
    {
        return preg_match(self::DOMESTIC_NANP, $dialed) ? '1' . $dialed : $dialed;
    }

    public static function internationalThreadAddress($address)
    {
        if (!preg_match('/^\+?([0-9]+)$/D', $address, $match)) {
            return $address;
        }
        // Keep existing digits-only threads unless dropping + would redirect a later reply.
        return preg_match(self::DOMESTIC_NANP, $match[1]) ? '+' . $match[1] : $match[1];
    }
}
