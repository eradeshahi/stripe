<?php

namespace App\Billing\Support;

/** The officially assigned ISO 3166-1 alpha-2 codes, plus XK (Kosovo), which Stripe and the gateways use. */
final class Countries
{
    private const CODES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ '
        .'CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR '
        .'GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP '
        .'KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ '
        .'NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW '
        .'SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ '
        .'UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';

    /** @return list<string> */
    public static function codes(): array
    {
        return explode(' ', self::CODES);
    }

    public static function valid(?string $code): bool
    {
        return $code !== null && in_array(strtoupper($code), self::codes(), true);
    }

    /** Uppercased code, or the input untouched when it is not a string (validation rejects those). */
    public static function normalize(mixed $code): mixed
    {
        return is_string($code) ? strtoupper(trim($code)) : $code;
    }

    /** The country field of an address uppercased; other keys untouched. @param  array<string, mixed>  $address */
    public static function normalizeAddress(array $address): array
    {
        if (isset($address['country'])) {
            $address['country'] = self::normalize($address['country']);
        }

        return $address;
    }

    /** Country names keyed by code in the locale (PHP intl; the code itself when intl is missing). @return array<string, string> */
    public static function names(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $names = [];

        foreach (self::codes() as $code) {
            $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, $locale) : '';
            $names[$code] = $name !== '' && $name !== '-'.$code ? $name : $code;
        }

        asort($names);

        return $names;
    }
}
