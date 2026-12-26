<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Countable;
use DateTimeInterface;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\InlinesOnly\InlinesOnlyExtension;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\MarkdownConverter;
use LogicException;
use RuntimeException;
use Stringable as BaseStringable;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Throwable;
use Traversable;
use voku\helper\ASCII;

use function array_all;
use function array_any;
use function array_diff;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_reduce;
use function array_reverse;
use function array_shift;
use function array_values;
use function base64_decode;
use function base64_encode;
use function call_user_func;
use function ceil;
use function count;
use function ctype_lower;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_countable;
use function is_iterable;
use function is_string;
use function iterator_to_array;
use function lcfirst;
use function ltrim;
use function max;
use function mb_check_encoding;
use function mb_convert_case;
use function mb_lcfirst;
use function mb_str_pad;
use function mb_str_split;
use function mb_strimwidth;
use function mb_strlen;
use function mb_strpos;
use function mb_strrpos;
use function mb_strtolower;
use function mb_strtoupper;
use function mb_strwidth;
use function mb_substr;
use function mb_ucfirst;
use function ord;
use function preg_last_error_msg;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function preg_split;
use function random_bytes;
use function random_int;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_ireplace;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function str_word_count;
use function strcasecmp;
use function strip_tags;
use function strlen;
use function strpos;
use function strrpos;
use function strstr;
use function strtolower;
use function strtr;
use function substr;
use function substr_count;
use function substr_replace;
use function trim;
use function ucwords;
use function wordwrap;

class Str
{
    use Macroable;

    /**
     * The list of characters that are considered "invisible" in strings.
     */
    public const string INVISIBLE_CHARACTERS = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}\x{2001}\x{2002}\x{2003}\x{2004}\x{2005}\x{2006}\x{2007}\x{2008}\x{2009}\x{200A}\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{202F}\x{205F}\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}\x{2065}\x{206A}\x{206B}\x{206C}\x{206D}\x{206E}\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}\x{1D174}\x{1D175}\x{1D176}\x{1D177}\x{1D178}\x{1D179}\x{1D17A}\x{E0020}';

    /**
     * The default URL protocols accepted by Str::isUrl().
     */
    private const array DEFAULT_URL_PROTOCOLS = [
        'aaa' => true, 'aaas' => true, 'about' => true, 'acap' => true, 'acct' => true, 'acd' => true,
        'acr' => true, 'adiumxtra' => true, 'adt' => true, 'afp' => true, 'afs' => true, 'aim' => true,
        'amss' => true, 'android' => true, 'appdata' => true, 'apt' => true, 'ark' => true,
        'attachment' => true, 'aw' => true, 'barion' => true, 'beshare' => true, 'bitcoin' => true,
        'bitcoincash' => true, 'blob' => true, 'bolo' => true, 'browserext' => true, 'calculator' => true,
        'callto' => true, 'cap' => true, 'cast' => true, 'casts' => true, 'chrome' => true,
        'chrome-extension' => true, 'cid' => true, 'coap' => true, 'coap+tcp' => true, 'coap+ws' => true,
        'coaps' => true, 'coaps+tcp' => true, 'coaps+ws' => true, 'com-eventbrite-attendee' => true,
        'content' => true, 'conti' => true, 'crid' => true, 'cvs' => true, 'dab' => true, 'data' => true,
        'dav' => true, 'diaspora' => true, 'dict' => true, 'did' => true, 'dis' => true,
        'dlna-playcontainer' => true, 'dlna-playsingle' => true, 'dns' => true, 'dntp' => true,
        'dpp' => true, 'drm' => true, 'drop' => true, 'dtn' => true, 'dvb' => true, 'ed2k' => true,
        'elsi' => true, 'example' => true, 'facetime' => true, 'fax' => true, 'feed' => true,
        'feedready' => true, 'file' => true, 'filesystem' => true, 'finger' => true,
        'first-run-pen-experience' => true, 'fish' => true, 'fm' => true, 'ftp' => true,
        'fuchsia-pkg' => true, 'geo' => true, 'gg' => true, 'git' => true, 'gizmoproject' => true,
        'go' => true, 'gopher' => true, 'graph' => true, 'gtalk' => true, 'h323' => true, 'ham' => true,
        'hcap' => true, 'hcp' => true, 'http' => true, 'https' => true, 'hxxp' => true, 'hxxps' => true,
        'hydrazone' => true, 'iax' => true, 'icap' => true, 'icon' => true, 'im' => true, 'imap' => true,
        'info' => true, 'iotdisco' => true, 'ipn' => true, 'ipp' => true, 'ipps' => true, 'irc' => true,
        'irc6' => true, 'ircs' => true, 'iris' => true, 'iris.beep' => true, 'iris.lwz' => true,
        'iris.xpc' => true, 'iris.xpcs' => true, 'isostore' => true, 'itms' => true, 'jabber' => true,
        'jar' => true, 'jms' => true, 'keyparc' => true, 'lastfm' => true, 'ldap' => true, 'ldaps' => true,
        'leaptofrogans' => true, 'lorawan' => true, 'lvlt' => true, 'magnet' => true, 'mailserver' => true,
        'mailto' => true, 'maps' => true, 'market' => true, 'message' => true, 'mid' => true, 'mms' => true,
        'modem' => true, 'mongodb' => true, 'moz' => true, 'ms-access' => true,
        'ms-browser-extension' => true, 'ms-calculator' => true, 'ms-drive-to' => true,
        'ms-enrollment' => true, 'ms-excel' => true, 'ms-eyecontrolspeech' => true,
        'ms-gamebarservices' => true, 'ms-gamingoverlay' => true, 'ms-getoffice' => true, 'ms-help' => true,
        'ms-infopath' => true, 'ms-inputapp' => true, 'ms-lockscreencomponent-config' => true,
        'ms-media-stream-id' => true, 'ms-mixedrealitycapture' => true, 'ms-mobileplans' => true,
        'ms-officeapp' => true, 'ms-people' => true, 'ms-project' => true, 'ms-powerpoint' => true,
        'ms-publisher' => true, 'ms-restoretabcompanion' => true, 'ms-screenclip' => true,
        'ms-screensketch' => true, 'ms-search' => true, 'ms-search-repair' => true,
        'ms-secondary-screen-controller' => true, 'ms-secondary-screen-setup' => true,
        'ms-settings' => true, 'ms-settings-airplanemode' => true, 'ms-settings-bluetooth' => true,
        'ms-settings-camera' => true, 'ms-settings-cellular' => true, 'ms-settings-cloudstorage' => true,
        'ms-settings-connectabledevices' => true, 'ms-settings-displays-topology' => true,
        'ms-settings-emailandaccounts' => true, 'ms-settings-language' => true,
        'ms-settings-location' => true, 'ms-settings-lock' => true, 'ms-settings-nfctransactions' => true,
        'ms-settings-notifications' => true, 'ms-settings-power' => true, 'ms-settings-privacy' => true,
        'ms-settings-proximity' => true, 'ms-settings-screenrotation' => true, 'ms-settings-wifi' => true,
        'ms-settings-workplace' => true, 'ms-spd' => true, 'ms-sttoverlay' => true, 'ms-transit-to' => true,
        'ms-useractivityset' => true, 'ms-virtualtouchpad' => true, 'ms-visio' => true,
        'ms-walk-to' => true, 'ms-whiteboard' => true, 'ms-whiteboard-cmd' => true, 'ms-word' => true,
        'msnim' => true, 'msrp' => true, 'msrps' => true, 'mss' => true, 'mtqp' => true, 'mumble' => true,
        'mupdate' => true, 'mvn' => true, 'news' => true, 'nfs' => true, 'ni' => true, 'nih' => true,
        'nntp' => true, 'notes' => true, 'ocf' => true, 'oid' => true, 'onenote' => true,
        'onenote-cmd' => true, 'opaquelocktoken' => true, 'openpgp4fpr' => true, 'pack' => true,
        'palm' => true, 'paparazzi' => true, 'payto' => true, 'pkcs11' => true, 'platform' => true,
        'pop' => true, 'pres' => true, 'prospero' => true, 'proxy' => true, 'pwid' => true, 'psyc' => true,
        'pttp' => true, 'qb' => true, 'query' => true, 'redis' => true, 'rediss' => true, 'reload' => true,
        'res' => true, 'resource' => true, 'rmi' => true, 'rsync' => true, 'rtmfp' => true, 'rtmp' => true,
        'rtsp' => true, 'rtsps' => true, 'rtspu' => true, 's3' => true, 'secondlife' => true,
        'service' => true, 'session' => true, 'sftp' => true, 'sgn' => true, 'shttp' => true,
        'sieve' => true, 'simpleledger' => true, 'sip' => true, 'sips' => true, 'skype' => true,
        'smb' => true, 'sms' => true, 'smtp' => true, 'snews' => true, 'snmp' => true, 'soap.beep' => true,
        'soap.beeps' => true, 'soldat' => true, 'spiffe' => true, 'spotify' => true, 'ssh' => true,
        'steam' => true, 'stun' => true, 'stuns' => true, 'submit' => true, 'svn' => true, 'tag' => true,
        'teamspeak' => true, 'tel' => true, 'teliaeid' => true, 'telnet' => true, 'tftp' => true,
        'tg' => true, 'things' => true, 'thismessage' => true, 'tip' => true, 'tn3270' => true,
        'tool' => true, 'ts3server' => true, 'turn' => true, 'turns' => true, 'tv' => true, 'udp' => true,
        'unreal' => true, 'urn' => true, 'ut2004' => true, 'v-event' => true, 'vemmi' => true,
        'ventrilo' => true, 'videotex' => true, 'vnc' => true, 'view-source' => true, 'wais' => true,
        'webcal' => true, 'wpid' => true, 'ws' => true, 'wss' => true, 'wtai' => true, 'wyciwyg' => true,
        'xcon' => true, 'xcon-userid' => true, 'xfire' => true, 'xmlrpc.beep' => true,
        'xmlrpc.beeps' => true, 'xmpp' => true, 'xri' => true, 'ymsgr' => true, 'z39.50' => true,
        'z39.50r' => true, 'z39.50s' => true,
    ];

    /**
     * The pattern used to validate URLs after the "scheme://" prefix.
     *
     * Derived from Symfony\Component\Validator\Constraints\UrlValidator (5.0.7).
     * (c) Fabien Potencier <fabien@symfony.com> http://symfony.com
     */
    private const string URL_PATTERN = '~\G
        (((?:[\_\.\pL\pN-]|%[0-9A-Fa-f]{2})+:)?((?:[\_\.\pL\pN-]|%[0-9A-Fa-f]{2})+)@)?  # basic auth
        (
            (?:
                (?:
                    (?:[\pL\pN\pS\pM\-\_]++\.)+
                    (?:
                        (?:xn--[a-z0-9-]++)     # punycode in tld
                        |
                        (?:[\pL\pN\pM]++)       # no punycode in tld
                    )
                )                               # a multi-level domain name
                    |
                [a-z0-9\-\_]++                  # a single-level domain name
            )\.?
                |                               # or
            \d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}  # an IP address
                |                               # or
            \[
                (?:(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){6})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:::(?:(?:(?:[0-9a-f]{1,4})):){5})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){4})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,1}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){3})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,2}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){2})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,3}(?:(?:[0-9a-f]{1,4})))?::(?:(?:[0-9a-f]{1,4})):)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,4}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,5}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,6}(?:(?:[0-9a-f]{1,4})))?::))))
            \]  # an IPv6 address
        )
        (:[0-9]+)?                              # a port (optional)
        (?:/ (?:[\pL\pN\-._\~!$&\'()*+,;=:@]|%[0-9A-Fa-f]{2})* )*          # a path
        (?:\? (?:[\pL\pN\-._\~!$&\'\[\]()*+,;=:@/?]|%[0-9A-Fa-f]{2})* )?   # a query (optional)
        (?:\# (?:[\pL\pN\-._\~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})* )?       # a fragment (optional)
    $~ixu';

    /**
     * The callback that should be used to generate UUIDs.
     *
     * @var null|(Closure(): (string|Uuid))
     */
    protected static ?Closure $uuidFactory = null;

    /**
     * The callback that should be used to generate ULIDs.
     *
     * @var null|(Closure(): Ulid)
     */
    protected static ?Closure $ulidFactory = null;

    /**
     * The callback that should be used to generate random strings.
     *
     * @var null|(Closure(int): string)
     */
    protected static ?Closure $randomStringFactory = null;

    /**
     * Get a new stringable object from the given string.
     */
    public static function of(mixed $string): Stringable
    {
        return new Stringable($string);
    }

    /**
     * Translate the given message and get a new stringable object.
     *
     * @param array<array-key, mixed> $replace
     */
    public static function trans(string $key, array $replace = [], ?string $locale = null): Stringable
    {
        return new Stringable(__($key, $replace, $locale));
    }

    /**
     * Return the remainder of a string after the first occurrence of a given value.
     */
    public static function after(string $subject, string|int|float|bool|BaseStringable|null $search): string
    {
        $search = (string) $search;

        return $search === '' ? $subject : array_reverse(explode($search, $subject, 2))[0];
    }

    /**
     * Return the remainder of a string after the last occurrence of a given value.
     */
    public static function afterLast(string $subject, string|int|float|bool|BaseStringable|null $search): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        $position = mb_strrpos($subject, $search);

        if ($position === false) {
            return $subject;
        }

        return mb_substr($subject, $position + mb_strlen($search));
    }

    /**
     * Transliterate a UTF-8 value to ASCII.
     */
    public static function ascii(string|int|float|bool|BaseStringable|null $value, string $language = 'en'): string
    {
        // @phpstan-ignore argument.type (@TODO: Remove once portable-ascii accepts locale strings in the to_ascii() PHPDoc.)
        return ASCII::to_ascii((string) $value, $language, replace_single_chars_only: false);
    }

    /**
     * Transliterate a string to its closest ASCII representation.
     */
    public static function transliterate(string|int|float|bool|BaseStringable|null $string, ?string $unknown = '?', bool $strict = false): string
    {
        return ASCII::to_transliterate((string) $string, $unknown, $strict);
    }

    /**
     * Get the portion of a string before the first occurrence of a given value.
     */
    public static function before(string $subject, string|int|float|bool|BaseStringable|null $search): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        $result = strstr($subject, $search, true);

        return $result === false ? $subject : $result;
    }

    /**
     * Get the portion of a string before the last occurrence of a given value.
     */
    public static function beforeLast(string $subject, string|int|float|bool|BaseStringable|null $search): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        $pos = mb_strrpos($subject, $search);

        if ($pos === false) {
            return $subject;
        }

        // Character offsets use the internal encoding, which can differ from Str::substr's UTF-8 default.
        return mb_substr($subject, 0, $pos);
    }

    /**
     * Get the portion of a string between two given values.
     */
    public static function between(string $subject, string|int|float|bool|BaseStringable|null $from, string|int|float|bool|BaseStringable|null $to): string
    {
        $from = (string) $from;
        $to = (string) $to;

        if ($from === '' || $to === '') {
            return $subject;
        }

        return static::beforeLast(static::after($subject, $from), $to);
    }

    /**
     * Get the smallest possible portion of a string between two given values.
     */
    public static function betweenFirst(string $subject, string|int|float|bool|BaseStringable|null $from, string|int|float|bool|BaseStringable|null $to): string
    {
        $from = (string) $from;
        $to = (string) $to;

        if ($from === '' || $to === '') {
            return $subject;
        }

        return static::before(static::after($subject, $from), $to);
    }

    /**
     * Convert a value to camel case.
     *
     * @return ($value is '' ? '' : string)
     */
    public static function camel(string $value): string
    {
        if (static::class !== self::class) {
            return static::lcfirst(static::studly($value));
        }

        return self::studlyWords($value, camel: true);
    }

    /**
     * Get the character at the specified index.
     */
    public static function charAt(string $subject, int $index): string|false
    {
        $length = mb_strlen($subject);

        if ($index < 0 ? $index < -$length : $index > $length - 1) {
            return false;
        }

        return mb_substr($subject, $index, 1);
    }

    /**
     * Remove the given string(s) if it exists at the start of the haystack.
     *
     * @param string|string[] $needle
     */
    public static function chopStart(string $subject, string|array $needle): string
    {
        foreach ((array) $needle as $n) {
            if ($n !== '' && str_starts_with($subject, $n)) {
                return mb_substr($subject, mb_strlen($n));
            }
        }

        return $subject;
    }

    /**
     * Remove the given string(s) if it exists at the end of the haystack.
     *
     * @param string|string[] $needle
     */
    public static function chopEnd(string $subject, string|array $needle): string
    {
        foreach ((array) $needle as $n) {
            if ($n !== '' && str_ends_with($subject, $n)) {
                $length = mb_strlen($n);

                // A byte suffix match can start inside a multibyte character.
                if (mb_substr($subject, -$length) === $n) {
                    return mb_substr($subject, 0, -$length);
                }
            }
        }

        return $subject;
    }

    /**
     * Determine if a given string contains a given substring.
     *
     * @param iterable<string>|string $needles
     * @return ($needles is array{} ? false : ($haystack is non-empty-string ? bool : false))
     */
    public static function contains(string $haystack, string|iterable $needles, bool $ignoreCase = false): bool
    {
        if ($ignoreCase) {
            $haystack = mb_strtolower($haystack);
        }

        if (is_string($needles)) {
            $needle = $ignoreCase ? mb_strtolower($needles) : $needles;

            return $needle !== '' && str_contains($haystack, $needle);
        }

        foreach ($needles as $needle) {
            if ($ignoreCase) {
                $needle = mb_strtolower($needle);
            }

            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given string contains all array values.
     *
     * @param iterable<string> $needles
     * @return ($needles is array{} ? false : ($haystack is non-empty-string ? bool : false))
     */
    public static function containsAll(string $haystack, iterable $needles, bool $ignoreCase = false): bool
    {
        $any = false;

        foreach ($needles as $needle) {
            $any = true;

            if (! static::contains($haystack, $needle, $ignoreCase)) {
                return false;
            }
        }

        return $any;
    }

    /**
     * Determine if a given string doesn't contain a given substring.
     *
     * @param iterable<string>|string $needles
     * @return ($needles is array{} ? true : ($haystack is non-empty-string ? bool : true))
     */
    public static function doesntContain(string $haystack, string|iterable $needles, bool $ignoreCase = false): bool
    {
        return ! static::contains($haystack, $needles, $ignoreCase);
    }

    /**
     * Convert the case of a string.
     *
     * @param MB_CASE_FOLD|MB_CASE_FOLD_SIMPLE|MB_CASE_LOWER|MB_CASE_LOWER_SIMPLE|MB_CASE_TITLE|MB_CASE_TITLE_SIMPLE|MB_CASE_UPPER|MB_CASE_UPPER_SIMPLE $mode
     * @return ($string is '' ? '' : string)
     */
    public static function convertCase(string $string, int $mode = MB_CASE_FOLD, ?string $encoding = 'UTF-8'): string
    {
        return mb_convert_case($string, $mode, $encoding);
    }

    /**
     * Get the plural form of an English word with the count prepended.
     *
     * @param array<array-key, mixed>|Countable|int $count
     */
    public static function counted(string $value, int|array|Countable $count): string
    {
        return static::plural($value, $count, prependCount: true);
    }

    /**
     * Replace consecutive instances of a given character with a single character in the given string.
     *
     * @param array<string>|string $characters
     * @return ($string is '' ? '' : string)
     */
    public static function deduplicate(string $string, array|string $characters = ' '): string
    {
        if (is_string($characters)) {
            return preg_replace('/' . preg_quote($characters, '/') . '+/u', $characters, $string) ?? throw new RuntimeException(preg_last_error_msg());
        }

        return array_reduce(
            $characters,
            fn ($carry, $character) => preg_replace('/' . preg_quote($character, '/') . '+/u', $character, $carry) ?? throw new RuntimeException(preg_last_error_msg()),
            $string
        );
    }

    /**
     * Determine if a given string ends with a given substring.
     *
     * @param null|BaseStringable|bool|float|int|iterable<null|BaseStringable|bool|float|int|string>|string $needles
     * @return ($needles is array{} ? false : ($haystack is null|''|false ? false : bool))
     */
    public static function endsWith(string|int|float|bool|BaseStringable|null $haystack, string|int|float|bool|BaseStringable|iterable|null $needles): bool
    {
        if ($haystack === null) {
            return false;
        }

        $haystack = (string) $haystack;

        if (! is_iterable($needles)) {
            $needle = (string) $needles;

            return $needle !== '' && str_ends_with($haystack, $needle);
        }

        foreach ($needles as $needle) {
            $needle = (string) $needle;

            if ($needle !== '' && str_ends_with($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given string doesn't end with a given substring.
     *
     * @param null|BaseStringable|bool|float|int|iterable<null|BaseStringable|bool|float|int|string>|string $needles
     * @return ($needles is array{} ? true : ($haystack is null|''|false ? true : bool))
     */
    public static function doesntEndWith(string|int|float|bool|BaseStringable|null $haystack, string|int|float|bool|BaseStringable|iterable|null $needles): bool
    {
        return ! static::endsWith($haystack, $needles);
    }

    /**
     * Extract an excerpt from text that matches the first instance of a phrase.
     *
     * @param array{radius?: int, omission?: string} $options
     */
    public static function excerpt(string|int|float|bool|BaseStringable|null $text, string|int|float|bool|BaseStringable|null $phrase = '', array $options = []): ?string
    {
        $text = (string) $text;
        $phrase = (string) $phrase;

        $radius = $options['radius'] ?? 100;
        $omission = $options['omission'] ?? '...';

        preg_match('/^(.*?)(' . preg_quote($phrase, '/') . ')(.*)$/iu', $text, $matches);

        if (empty($matches)) {
            return null;
        }

        $start = ltrim($matches[1]);

        $start = (new Stringable(mb_substr($start, max(mb_strlen($start, 'UTF-8') - $radius, 0), $radius, 'UTF-8')))->ltrim()->unless(
            fn ($startWithRadius) => $startWithRadius->exactly($start),
            fn ($startWithRadius) => $startWithRadius->prepend($omission),
        );

        $end = rtrim($matches[3]);

        $end = (new Stringable(mb_substr($end, 0, $radius, 'UTF-8')))->rtrim()->unless(
            fn ($endWithRadius) => $endWithRadius->exactly($end),
            fn ($endWithRadius) => $endWithRadius->append($omission),
        );

        return $start->append($matches[2], $end->toString())->toString();
    }

    /**
     * Cap a string with a single instance of a given value.
     *
     * @return ($value is '' ? ($cap is '' ? '' : non-empty-string) : non-empty-string)
     */
    public static function finish(string $value, string $cap): string
    {
        if ($cap === '') {
            return $value;
        }

        if (! str_ends_with($value, $cap)) {
            return $value . $cap;
        }

        if (! str_ends_with($value, $cap . $cap)) {
            return $value;
        }

        $quoted = preg_quote($cap, '/');

        return preg_replace('/(?:' . $quoted . ')+$/u', '', $value) . $cap;
    }

    /**
     * Wrap the string with the given strings.
     *
     * @return ($value is '' ? ($before is '' ? ($after is '' ? '' : ($after is null ? '' : non-empty-string)) : non-empty-string) : non-empty-string)
     */
    public static function wrap(string $value, string $before, ?string $after = null): string
    {
        return $before . $value . ($after ?? $before);
    }

    /**
     * Unwrap the string with the given strings.
     */
    public static function unwrap(string $value, string $before, ?string $after = null): string
    {
        if (static::startsWith($value, $before)) {
            $value = mb_substr($value, mb_strlen($before));
        }

        if (static::endsWith($value, $after ??= $before)) {
            $length = mb_strlen($after);

            // Unlike a prefix, a byte suffix match can start inside a character.
            if (mb_substr($value, -$length) === $after) {
                $value = mb_substr($value, 0, -$length);
            }
        }

        return $value;
    }

    /**
     * Determine if a given string matches a given pattern.
     *
     * @param null|BaseStringable|bool|float|int|iterable<null|BaseStringable|bool|float|int|string>|string $pattern
     */
    public static function is(string|int|float|bool|BaseStringable|iterable|null $pattern, string|int|float|bool|BaseStringable|null $value, bool $ignoreCase = false): bool
    {
        $value = (string) $value;

        if (! is_iterable($pattern)) {
            $pattern = [$pattern];
        }

        foreach ($pattern as $pattern) {
            $pattern = (string) $pattern;

            // If the given value is an exact match we can of course return true right
            // from the beginning. Otherwise, we will translate asterisks and do an
            // actual pattern match against the two strings to see if they match.
            if ($pattern === '*' || $pattern === $value) {
                return true;
            }

            if ($ignoreCase && mb_strtolower($pattern) === mb_strtolower($value)) {
                return true;
            }

            // Unlike Laravel, a pattern without a wildcard skips the regex: it can only match the value checked above.
            // Case-insensitive matching keeps the regex, since PCRE case folding can match where lowercasing does not.
            if (! $ignoreCase && ! str_contains($pattern, '*')) {
                continue;
            }

            $pattern = preg_quote($pattern, '#');

            // Asterisks are translated into zero-or-more regular expression wildcards
            // to make it convenient to check if the strings starts with the given
            // pattern such as "library/*", making any string check convenient.
            $pattern = str_replace('\*', '.*', $pattern);

            if (preg_match('#^' . $pattern . '\z#' . ($ignoreCase ? 'isu' : 'su'), $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given string is 7 bit ASCII.
     */
    public static function isAscii(string|int|float|bool|BaseStringable|null $value): bool
    {
        return ASCII::is_ascii((string) $value);
    }

    /**
     * Determine if a given value is valid JSON.
     *
     * @phpstan-assert-if-true =non-empty-string $value
     */
    public static function isJson(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return Json::validate($value);
    }

    /**
     * Determine if a given value is a valid URL.
     *
     * @param string[] $protocols
     *
     * @phpstan-assert-if-true =non-empty-string $value
     */
    public static function isUrl(mixed $value, array $protocols = []): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $schemeEnd = strpos($value, '://');

        if ($schemeEnd === false) {
            return false;
        }

        // Validate the scheme in PHP so matching stays ASCII case-insensitive on PCRE2 < 10.43 and keeps URL_PATTERN constant.
        $scheme = substr($value, 0, $schemeEnd);

        $hasValidProtocol = $protocols === []
            ? isset(self::DEFAULT_URL_PROTOCOLS[strtolower($scheme)])
            : array_any($protocols, static fn (string $protocol): bool => strcasecmp($scheme, $protocol) === 0);

        if (! $hasValidProtocol) {
            return false;
        }

        return preg_match(self::URL_PATTERN, $value, offset: $schemeEnd + 3) > 0;
    }

    /**
     * Determine if a given value is a valid UUID.
     *
     * @param null|'max'|'nil'|int<0, 8> $version
     *
     * @phpstan-assert-if-true =non-empty-string $value
     */
    public static function isUuid(mixed $value, int|string|null $version = null): bool
    {
        if (! is_string($value)) {
            return false;
        }

        // Require hyphenated text even for versioned checks, unlike Ramsey's parser.
        if (preg_match('/^[\da-fA-F]{8}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{12}$/D', $value) !== 1) {
            return false;
        }

        if ($version === null) {
            return true;
        }

        if ($version === 0 || $version === 'nil') {
            return $value === '00000000-0000-0000-0000-000000000000';
        }

        if ($version === 'max') {
            return strtolower($value) === 'ffffffff-ffff-ffff-ffff-ffffffffffff';
        }

        return (int) $value[14] === $version && str_contains('89abAB', $value[19]);
    }

    /**
     * Determine if a given value is a valid ULID.
     *
     * @phpstan-assert-if-true =non-empty-string $value
     */
    public static function isUlid(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return Ulid::isValid($value);
    }

    /**
     * Convert a string to kebab case.
     *
     * @return ($value is '' ? '' : string)
     */
    public static function kebab(string $value): string
    {
        return static::snake($value, '-');
    }

    /**
     * Return the length of the given string.
     *
     * @return non-negative-int
     */
    public static function length(string $value, ?string $encoding = null): int
    {
        return mb_strlen($value, $encoding);
    }

    /**
     * Limit the number of characters in a string.
     */
    public static function limit(string $value, int $limit = 100, string $end = '...', bool $preserveWords = false): string
    {
        if (mb_strwidth($value, 'UTF-8') <= $limit) {
            return $value;
        }

        if (! $preserveWords) {
            return rtrim(mb_strimwidth($value, 0, $limit, '', 'UTF-8')) . $end;
        }

        $value = trim(preg_replace('/[\n\r]+/', ' ', strip_tags($value)) ?? throw new RuntimeException(preg_last_error_msg()));

        $trimmed = rtrim(mb_strimwidth($value, 0, $limit, '', 'UTF-8'));

        if (mb_substr($value, $limit, 1, 'UTF-8') === ' ') {
            return $trimmed . $end;
        }

        return preg_replace('/(.*)\s.*/', '$1', $trimmed) . $end;
    }

    /**
     * Convert the given string to lower-case.
     *
     * @return ($value is '' ? '' : lowercase-string&non-empty-string)
     */
    public static function lower(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    /**
     * Limit the number of words in a string.
     */
    public static function words(string $value, int $words = 100, string $end = '...'): string
    {
        preg_match('/^\s*+(?:\S++\s*+){1,' . $words . '}/u', $value, $matches);

        if (! isset($matches[0]) || static::length($value) === static::length($matches[0])) {
            return $value;
        }

        return rtrim($matches[0]) . $end;
    }

    /**
     * Convert GitHub flavored Markdown into HTML.
     *
     * @param array<string, mixed> $options
     * @param ExtensionInterface[] $extensions
     * @return ($string is '' ? '' : string)
     */
    public static function markdown(string|int|float|bool|BaseStringable|null $string, array $options = [], array $extensions = []): string
    {
        $string = (string) $string;

        $converter = new GithubFlavoredMarkdownConverter($options);

        $environment = $converter->getEnvironment();

        foreach ($extensions as $extension) {
            $environment->addExtension($extension);
        }

        return (string) $converter->convert($string);
    }

    /**
     * Convert inline Markdown into HTML.
     *
     * @param array<string, mixed> $options
     * @param ExtensionInterface[] $extensions
     * @return ($string is '' ? '' : string)
     */
    public static function inlineMarkdown(string|int|float|bool|BaseStringable|null $string, array $options = [], array $extensions = []): string
    {
        $string = (string) $string;

        $environment = new Environment($options);

        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addExtension(new InlinesOnlyExtension);

        foreach ($extensions as $extension) {
            $environment->addExtension($extension);
        }

        $converter = new MarkdownConverter($environment);

        return (string) $converter->convert($string);
    }

    /**
     * Mask a portion of a string with a repeated character.
     */
    public static function mask(string $string, string|BaseStringable $character, int $index, ?int $length = null, string $encoding = 'UTF-8'): string
    {
        $character = (string) $character;

        if ($character === '') {
            return $string;
        }

        $segment = mb_substr($string, $index, $length, $encoding);

        if ($segment === '') {
            return $string;
        }

        $strlen = mb_strlen($string, $encoding);
        $startIndex = $index;

        if ($index < 0) {
            $startIndex = $index < -$strlen ? 0 : $strlen + $index;
        }

        $start = mb_substr($string, 0, $startIndex, $encoding);
        $segmentLen = mb_strlen($segment, $encoding);
        $end = mb_substr($string, $startIndex + $segmentLen, null, $encoding);

        return $start . str_repeat(mb_substr($character, 0, 1, $encoding), $segmentLen) . $end;
    }

    /**
     * Get the string matching the given pattern.
     */
    public static function match(string $pattern, string $subject): string
    {
        preg_match($pattern, $subject, $matches);

        if (! $matches) {
            return '';
        }

        return $matches[1] ?? $matches[0];
    }

    /**
     * Determine if a given string matches a given pattern.
     *
     * @param iterable<string>|string $pattern
     * @return ($pattern is array{} ? false : bool)
     */
    public static function isMatch(string|iterable $pattern, string $value): bool
    {
        if (is_string($pattern)) {
            return preg_match($pattern, $value) === 1;
        }

        foreach ($pattern as $regex) {
            if (preg_match((string) $regex, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the string matching the given pattern.
     *
     * @return Collection<int, string>
     */
    public static function matchAll(string $pattern, string $subject): Collection
    {
        preg_match_all($pattern, $subject, $matches);

        if (empty($matches[0])) {
            return new Collection;
        }

        return new Collection($matches[1] ?? $matches[0]);
    }

    /**
     * Remove all non-numeric characters from a string.
     *
     * @param string|string[] $value
     * @return ($value is string ? string : string[])
     */
    public static function numbers(string|array $value): string|array
    {
        return preg_replace('/\D/', '', $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Pad both sides of a string with another.
     */
    public static function padBoth(string $value, int $length, string $pad = ' '): string
    {
        return mb_str_pad($value, $length, $pad, STR_PAD_BOTH);
    }

    /**
     * Pad the left side of a string with another.
     */
    public static function padLeft(string $value, int $length, string $pad = ' '): string
    {
        return mb_str_pad($value, $length, $pad, STR_PAD_LEFT);
    }

    /**
     * Pad the right side of a string with another.
     */
    public static function padRight(string $value, int $length, string $pad = ' '): string
    {
        return mb_str_pad($value, $length, $pad, STR_PAD_RIGHT);
    }

    /**
     * Parse a Class[@]method style callback into class and method.
     *
     * @return ($default is string ? array{string, string} : array{string, null|string})
     */
    public static function parseCallback(string $callback, ?string $default = null): array
    {
        if (static::contains($callback, "@anonymous\0")) {
            if (static::substrCount($callback, '@') > 1) {
                return [
                    static::beforeLast($callback, '@'),
                    static::afterLast($callback, '@'),
                ];
            }

            return [$callback, $default];
        }

        // @phpstan-ignore return.type (splitting at a known delimiter with a limit of two gives two strings)
        return static::contains($callback, '@') ? explode('@', $callback, 2) : [$callback, $default];
    }

    /**
     * Get the plural form of an English word.
     *
     * @param array<array-key, mixed>|Countable|int $count
     */
    public static function plural(string $value, int|array|Countable $count = 2, bool $prependCount = false): string
    {
        if (is_countable($count)) {
            $count = count($count);
        }

        return ($prependCount ? Number::format($count) . ' ' : '') . Pluralizer::plural($value, $count);
    }

    /**
     * Pluralize the last word of an English, studly caps case string.
     *
     * @param array<array-key, mixed>|Countable|int $count
     */
    public static function pluralStudly(string $value, int|array|Countable $count = 2): string
    {
        $parts = self::splitWords($value, '/(.)(?=[A-Z])/u', PREG_SPLIT_DELIM_CAPTURE);

        $lastWord = array_pop($parts);

        return implode('', $parts) . self::plural($lastWord, $count);
    }

    /**
     * Pluralize the last word of an English, Pascal caps case string.
     *
     * @param array<array-key, mixed>|Countable|int $count
     */
    public static function pluralPascal(string $value, int|array|Countable $count = 2): string
    {
        return static::pluralStudly($value, $count);
    }

    /**
     * Generate a random, secure password.
     *
     * @return ($length is positive-int ? ($letters is false ? ($numbers is true ? ($symbols is false ? ($spaces is false ? numeric-string : string) : string) : string) : string) : '')
     */
    public static function password(int $length = 32, bool $letters = true, bool $numbers = true, bool $symbols = true, bool $spaces = false): string
    {
        $password = new Collection;

        $options = (new Collection([
            'letters' => $letters === true ? [
                'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k',
                'l', 'm', 'n', 'o', 'p', 'q', 'r', 's', 't', 'u', 'v',
                'w', 'x', 'y', 'z', 'A', 'B', 'C', 'D', 'E', 'F', 'G',
                'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R',
                'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z',
            ] : null,
            'numbers' => $numbers === true ? [
                '0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
            ] : null,
            'symbols' => $symbols === true ? [
                '~', '!', '#', '$', '%', '^', '&', '*', '(', ')', '-',
                '_', '.', ',', '<', '>', '?', '/', '\\', '{', '}', '[',
                ']', '|', ':', ';',
            ] : null,
            'spaces' => $spaces === true ? [' '] : null,
        ]))
            ->filter();

        if ($options->isEmpty()) {
            throw new InvalidArgumentException('At least one character pool must be enabled.');
        }

        $allCharacters = $options->flatten();

        $options->shuffle()
            ->take(max(0, $length))
            ->each(fn (array $c): Collection => $password->push($c[random_int(0, count($c) - 1)]));

        $length = max(0, $length - $password->count());

        return $password->merge($allCharacters->pipe(
            fn (Collection $c): Collection => Collection::times($length, fn (): string => $c[random_int(0, $c->count() - 1)])
        ))->shuffle()->implode('');
    }

    /**
     * Find the multi-byte safe position of the first occurrence of a given substring in a string.
     *
     * @return ($needle is '' ? int : ($haystack is '' ? false : false|int))
     */
    public static function position(string $haystack, string $needle, int $offset = 0, ?string $encoding = null): int|false
    {
        return mb_strpos($haystack, $needle, $offset, $encoding);
    }

    /**
     * Generate a more truly "random" alpha-numeric string.
     */
    public static function random(int $length = 16): string
    {
        return (static::$randomStringFactory ?? function ($length) {
            $string = '';

            while (($len = strlen($string)) < $length) {
                $size = $length - $len;

                $bytesSize = (int) ceil($size / 3) * 3;

                // @phpstan-ignore argument.type (the loop only requests bytes while characters remain)
                $bytes = random_bytes($bytesSize);

                $string .= substr(str_replace(['/', '+', '='], '', base64_encode($bytes)), 0, $size);
            }

            return $string;
        })($length);
    }

    /**
     * Set the callable that will be used to generate random strings.
     *
     * The factory persists in a static property for the worker lifetime
     * and affects every subsequent random string generation.
     *
     * @param null|(callable(int): string) $factory
     */
    #[TestsOnly]
    public static function createRandomStringsUsing(?callable $factory = null): void
    {
        static::$randomStringFactory = $factory === null ? null : $factory(...);
    }

    /**
     * Set the sequence that will be used to generate random strings.
     *
     * The sequence factory persists in a static property for the worker
     * lifetime and affects every subsequent random string generation.
     *
     * @param string[] $sequence
     * @param null|(callable(int): string) $whenMissing
     */
    #[TestsOnly]
    public static function createRandomStringsUsingSequence(array $sequence, ?callable $whenMissing = null): void
    {
        $next = 0;

        $whenMissing ??= function ($length) use (&$next) {
            $factoryCache = static::$randomStringFactory;

            static::$randomStringFactory = null;

            try {
                $randomString = static::random($length);
            } finally {
                static::$randomStringFactory = $factoryCache;
            }

            ++$next;

            return $randomString;
        };

        static::createRandomStringsUsing(function ($length) use (&$next, $sequence, $whenMissing) {
            if (array_key_exists($next, $sequence)) {
                return $sequence[$next++];
            }

            return $whenMissing($length);
        });
    }

    /**
     * Indicate that random strings should be created normally and not using a custom factory.
     *
     * Clears the worker-wide random string factory; concurrent coroutines
     * may observe different random string behavior depending on timing.
     */
    #[TestsOnly]
    public static function createRandomStringsNormally(): void
    {
        static::$randomStringFactory = null;
    }

    /**
     * Repeat the given string.
     */
    public static function repeat(string $string, int $times): string
    {
        return str_repeat($string, $times);
    }

    /**
     * Replace a given value in the string sequentially with an array.
     *
     * @param non-empty-string $search
     * @param iterable<mixed> $replace
     */
    public static function replaceArray(string $search, iterable $replace, string $subject): string
    {
        // Indexing avoids repeatedly renumbering large binding lists while formatting query errors.
        $replace = is_array($replace) ? array_values($replace) : iterator_to_array($replace, false);
        $segments = explode($search, $subject);

        $result = array_shift($segments);

        foreach ($segments as $index => $segment) {
            $result .= self::toStringOr($replace[$index] ?? $search, $search) . $segment;
        }

        return $result;
    }

    /**
     * Convert the given value to a string or return the given fallback on failure.
     */
    private static function toStringOr(mixed $value, string $fallback): string
    {
        try {
            return (string) $value;
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $fallback;
        }
    }

    /**
     * Replace the given value in the given string.
     *
     * @template TKey of array-key
     *
     * @param iterable<string>|string $search
     * @param iterable<string>|string $replace
     * @param iterable<TKey, string>|string $subject
     * @return ($subject is string ? string : array<TKey, string>)
     */
    public static function replace(string|iterable $search, string|iterable $replace, string|iterable $subject, bool $caseSensitive = true): string|array
    {
        if ($search instanceof Traversable) {
            $search = iterator_to_array($search, false);
        }

        if ($replace instanceof Traversable) {
            $replace = iterator_to_array($replace, false);
        }

        if ($subject instanceof Traversable) {
            $subject = iterator_to_array($subject);
        }

        return $caseSensitive
            ? str_replace($search, $replace, $subject)
            : static::replaceWhileIgnoringCase($search, $replace, $subject);
    }

    /**
     * Replace the given value in the given string regardless of case.
     *
     * @template TKey of array-key
     *
     * @param string|string[] $search
     * @param string|string[] $replace
     * @param array<TKey, string>|string $subject
     * @return ($subject is string ? string : array<TKey, string>)
     */
    protected static function replaceWhileIgnoringCase(string|array $search, string|array $replace, string|array $subject): string|array
    {
        if (! is_array($search) && is_array($replace)) {
            return str_ireplace($search, $replace, $subject);
        }

        if (is_string($search) ? static::isAscii($search) : array_all($search, static::isAscii(...))) {
            return str_ireplace($search, $replace, $subject);
        }

        $searches = is_array($search) ? array_values($search) : [$search];

        $replacements = is_array($replace)
            ? array_values($replace)
            : array_fill(0, count($searches), $replace);

        // Validate every input first: replacement bytes can invalidate later UTF-8 matching.
        foreach ([$searches, $replacements, (array) $subject] as $values) {
            foreach ($values as $value) {
                if (! preg_match('//u', (string) $value)) {
                    return str_ireplace($search, $replace, $subject);
                }
            }
        }

        foreach ($searches as $index => $term) {
            $term = (string) $term;

            if ($term === '') {
                continue;
            }

            $replacement = (string) ($replacements[$index] ?? '');

            // ASCII terms retain native case folding even alongside Unicode terms.
            $subject = static::isAscii($term)
                ? str_ireplace($term, $replacement, $subject)
                : preg_replace_callback('/' . preg_quote($term, '/') . '/iu', fn (): string => $replacement, $subject) ?? throw new RuntimeException(preg_last_error_msg());
        }

        return $subject;
    }

    /**
     * Replace the first occurrence of a given value in the string.
     */
    public static function replaceFirst(string|int|float|bool|BaseStringable|null $search, string $replace, string $subject): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        $position = strpos($subject, $search);

        if ($position !== false) {
            return substr_replace($subject, $replace, $position, strlen($search));
        }

        return $subject;
    }

    /**
     * Replace the first occurrence of the given value if it appears at the start of the string.
     */
    public static function replaceStart(string|int|float|bool|BaseStringable|null $search, string $replace, string $subject): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        if (static::startsWith($subject, $search)) {
            return static::replaceFirst($search, $replace, $subject);
        }

        return $subject;
    }

    /**
     * Replace the last occurrence of a given value in the string.
     */
    public static function replaceLast(string $search, string $replace, string $subject): string
    {
        if ($search === '') {
            return $subject;
        }

        $position = strrpos($subject, $search);

        if ($position !== false) {
            return substr_replace($subject, $replace, $position, strlen($search));
        }

        return $subject;
    }

    /**
     * Replace the last occurrence of a given value if it appears at the end of the string.
     */
    public static function replaceEnd(string|int|float|bool|BaseStringable|null $search, string $replace, string $subject): string
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        if (static::endsWith($subject, $search)) {
            return static::replaceLast($search, $replace, $subject);
        }

        return $subject;
    }

    /**
     * Replace the patterns matching the given regular expression.
     *
     * @param string|string[] $pattern
     * @param (Closure(array<array-key, string>): string)|string|string[] $replace
     * @param string|string[] $subject
     * @return ($subject is array ? null|string[] : null|string)
     */
    public static function replaceMatches(string|array $pattern, Closure|array|string $replace, string|array $subject, int $limit = -1): string|array|null
    {
        if ($replace instanceof Closure) {
            return preg_replace_callback($pattern, $replace, $subject, $limit);
        }

        return preg_replace($pattern, $replace, $subject, $limit);
    }

    /**
     * Remove any occurrence of the given string in the subject.
     *
     * @param iterable<string>|string $search
     * @param iterable<string>|string $subject
     * @return ($subject is string ? string : string[])
     */
    public static function remove(string|iterable $search, string|iterable $subject, bool $caseSensitive = true): string|array
    {
        if ($search instanceof Traversable) {
            $search = iterator_to_array($search, false);
        }

        if ($subject instanceof Traversable) {
            $subject = iterator_to_array($subject);
        }

        return $caseSensitive
            ? str_replace($search, '', $subject)
            : static::replaceWhileIgnoringCase($search, '', $subject);
    }

    /**
     * Reverse the given string.
     */
    public static function reverse(string $value): string
    {
        return implode('', array_reverse(mb_str_split($value)));
    }

    /**
     * Begin a string with a single instance of a given value.
     *
     * @return ($value is '' ? ($prefix is '' ? '' : non-empty-string) : non-empty-string)
     */
    public static function start(string $value, string $prefix): string
    {
        if ($prefix === '') {
            return $value;
        }

        if (! str_starts_with($value, $prefix)) {
            return $prefix . $value;
        }

        if (! str_starts_with($value, $prefix . $prefix)) {
            return $value;
        }

        $quoted = preg_quote($prefix, '/');

        return $prefix . preg_replace('/^(?:' . $quoted . ')+/u', '', $value);
    }

    /**
     * Convert the given string to upper-case.
     *
     * @phpstan-return ($value is '' ? '' : non-empty-string&uppercase-string)
     */
    public static function upper(string $value): string
    {
        return mb_strtoupper($value, 'UTF-8');
    }

    /**
     * Convert the given string to proper case.
     */
    public static function title(string $value): string
    {
        return mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Split a Unicode string into words.
     *
     * @param PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY $flags
     * @return ($flags is PREG_SPLIT_NO_EMPTY ? list<string> : non-empty-list<string>)
     */
    private static function splitWords(string $value, string $pattern = '/\s+/u', int $flags = PREG_SPLIT_NO_EMPTY): array
    {
        $words = preg_split($pattern, $value, -1, $flags);

        if ($words === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return $words;
    }

    /**
     * Convert the given string to proper case for each word.
     */
    public static function headline(string $value): string
    {
        $parts = self::splitWords($value);

        $parts = count($parts) > 1
            ? array_map(static::title(...), $parts)
            : array_map(static::title(...), static::ucsplit(implode('_', $parts)));

        $collapsed = static::replace(['-', '_', ' '], '_', implode('_', $parts));

        return implode(' ', array_diff(explode('_', $collapsed), ['']));
    }

    /**
     * Get the "initials" representing each word in the provided string, optionally capitalizing.
     */
    public static function initials(string $value, bool $capitalize = false): string
    {
        $parts = self::splitWords($value);

        $parts = array_map(fn ($part) => mb_substr($part, 0, 1), $parts);

        $initials = implode('', $parts);

        return $capitalize ? static::upper($initials) : $initials;
    }

    /**
     * Convert the given string to APA-style title case.
     *
     * See: https://apastyle.apa.org/style-grammar-guidelines/capitalization/title-case
     */
    public static function apa(string $value): string
    {
        if (trim($value) === '') {
            return $value;
        }

        $minorWords = [
            'and', 'as', 'but', 'for', 'if', 'nor', 'or', 'so', 'yet', 'a', 'an',
            'the', 'at', 'by', 'in', 'of', 'off', 'on', 'per', 'to', 'up', 'via',
            'et', 'ou', 'un', 'une', 'la', 'le', 'les', 'de', 'du', 'des', 'par', 'à',
        ];

        $endPunctuation = ['.', '!', '?', ':', '—', ','];

        $words = self::splitWords($value);
        $wordCount = count($words);

        for ($i = 0; $i < $wordCount; ++$i) {
            $lowercaseWord = mb_strtolower($words[$i]);

            if (str_contains($lowercaseWord, '-')) {
                $hyphenatedWords = explode('-', $lowercaseWord);

                $hyphenatedWords = array_map(function ($part) use ($minorWords) {
                    return (in_array($part, $minorWords, true) && mb_strlen($part) <= 3)
                        ? $part
                        : mb_strtoupper(mb_substr($part, 0, 1)) . mb_substr($part, 1);
                }, $hyphenatedWords);

                $words[$i] = implode('-', $hyphenatedWords);

                if ($i === 0 || in_array(mb_substr($words[$i - 1], -1), $endPunctuation, true)) {
                    $words[$i] = static::ucfirst($words[$i]);
                }
            } else {
                if (in_array($lowercaseWord, $minorWords, true)
                    && mb_strlen($lowercaseWord) <= 3
                    && ! ($i === 0 || in_array(mb_substr($words[$i - 1], -1), $endPunctuation, true))) {
                    $words[$i] = $lowercaseWord;
                } else {
                    $words[$i] = mb_strtoupper(mb_substr($lowercaseWord, 0, 1)) . mb_substr($lowercaseWord, 1);
                }
            }
        }

        return implode(' ', $words);
    }

    /**
     * Get the singular form of an English word.
     */
    public static function singular(string $value): string
    {
        return Pluralizer::singular($value);
    }

    /**
     * Generate a URL friendly "slug" from a given string.
     *
     * @param array<string, string> $dictionary
     */
    public static function slug(string|int|float|bool|BaseStringable|null $title, string $separator = '-', ?string $language = 'en', array $dictionary = ['@' => 'at']): string
    {
        $title = (string) $title;

        $title = $language ? static::ascii($title, $language) : $title;

        // Convert all dashes/underscores into separator
        $flip = $separator === '-' ? '_' : '-';

        $title = preg_replace('![' . preg_quote($flip) . ']+!u', $separator, $title) ?? throw new RuntimeException(preg_last_error_msg());

        // Replace dictionary words
        foreach ($dictionary as $key => $value) {
            $dictionary[$key] = $separator . $value . $separator;
        }

        $title = str_replace(array_keys($dictionary), array_values($dictionary), $title);

        // Remove all characters that are not the separator, letters, numbers, or whitespace
        $title = preg_replace('![^' . preg_quote($separator) . '\pL\pN\s]+!u', '', static::lower($title)) ?? throw new RuntimeException(preg_last_error_msg());

        // Replace all separator characters and whitespace by a single separator
        $title = preg_replace('![' . preg_quote($separator) . '\s]+!u', $separator, $title) ?? throw new RuntimeException(preg_last_error_msg());

        return trim($title, $separator);
    }

    /**
     * Convert a string to snake case.
     */
    public static function snake(string $value, string $delimiter = '_'): string
    {
        if (! ctype_lower($value)) {
            $value = preg_replace('/\s+/u', '', ucwords($value)) ?? throw new RuntimeException(preg_last_error_msg());

            $value = static::lower(preg_replace('/(.)(?=[A-Z])/u', '$1' . $delimiter, $value) ?? throw new RuntimeException(preg_last_error_msg()));
        }

        return $value;
    }

    /**
     * Remove all whitespace from both ends of a string.
     */
    public static function trim(string $value, ?string $charlist = null): string
    {
        if ($charlist !== null) {
            return trim($value, $charlist);
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        // Native trim() already consumed its ASCII charlist. Only a multibyte
        // boundary or form feed can still match the Unicode whitespace set.
        if (ord($trimmed[0]) < 0x80
            && ord($trimmed[-1]) < 0x80
            && $trimmed[0] !== "\f"
            && $trimmed[-1] !== "\f") {
            return $trimmed;
        }

        $trimDefaultCharacters = " \n\r\t\v\0";

        $whitespace = '[\s' . self::INVISIBLE_CHARACTERS . $trimDefaultCharacters . ']';

        // The trailing match may only begin at the first character of a whitespace run, keeping this linear...
        return preg_replace('~^' . $whitespace . '+|' . $whitespace . '(?<!' . $whitespace . $whitespace . ')' . $whitespace . '*+$~u', '', $value) ?? $trimmed;
    }

    /**
     * Remove all whitespace from the beginning of a string.
     */
    public static function ltrim(string $value, ?string $charlist = null): string
    {
        if ($charlist === null) {
            $ltrimDefaultCharacters = " \n\r\t\v\0";

            return preg_replace('~^[\s' . self::INVISIBLE_CHARACTERS . $ltrimDefaultCharacters . ']+~u', '', $value) ?? ltrim($value);
        }

        return ltrim($value, $charlist);
    }

    /**
     * Remove all whitespace from the end of a string.
     */
    public static function rtrim(string $value, ?string $charlist = null): string
    {
        if ($charlist === null) {
            $rtrimDefaultCharacters = " \n\r\t\v\0";

            $whitespace = '[\s' . self::INVISIBLE_CHARACTERS . $rtrimDefaultCharacters . ']';

            // The match may only begin at the first character of a whitespace run, keeping this linear...
            return preg_replace('~' . $whitespace . '(?<!' . $whitespace . $whitespace . ')' . $whitespace . '*+$~u', '', $value) ?? rtrim($value);
        }

        return rtrim($value, $charlist);
    }

    /**
     * Remove all "extra" blank space from the given string.
     */
    public static function squish(string $value): string
    {
        return preg_replace('~(\s|\x{3164}|\x{1160})+~u', ' ', static::trim($value)) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Determine if a given string starts with a given substring.
     *
     * @param null|BaseStringable|bool|float|int|iterable<null|BaseStringable|bool|float|int|string>|string $needles
     * @return ($needles is array{} ? false : ($haystack is null|''|false ? false : bool))
     *
     * @phpstan-assert-if-true =non-empty-string|int|float|true|BaseStringable $haystack
     */
    public static function startsWith(string|int|float|bool|BaseStringable|null $haystack, string|int|float|bool|BaseStringable|iterable|null $needles): bool
    {
        if ($haystack === null) {
            return false;
        }

        $haystack = (string) $haystack;

        if (! is_iterable($needles)) {
            $needle = (string) $needles;

            return $needle !== '' && str_starts_with($haystack, $needle);
        }

        foreach ($needles as $needle) {
            $needle = (string) $needle;

            if ($needle !== '' && str_starts_with($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given string doesn't start with a given substring.
     *
     * @param null|BaseStringable|bool|float|int|iterable<null|BaseStringable|bool|float|int|string>|string $needles
     * @return ($needles is array{} ? true : ($haystack is null|''|false ? true : bool))
     *
     * @phpstan-assert-if-false =non-empty-string|int|float|true|BaseStringable $haystack
     */
    public static function doesntStartWith(string|int|float|bool|BaseStringable|null $haystack, string|int|float|bool|BaseStringable|iterable|null $needles): bool
    {
        return ! static::startsWith($haystack, $needles);
    }

    /**
     * Convert a value to studly caps case.
     *
     * @param bool $normalize when true, all-uppercase words (e.g. acronyms) are lowercased before conversion so "CBOR" becomes "Cbor" instead of "CBOR"
     * @return ($value is '' ? '' : string)
     */
    public static function studly(string $value, bool $normalize = false): string
    {
        if ($normalize) {
            $value = preg_replace_callback(
                '/(^|[-_ \s])([A-Z]+)(?=[-_ \s]|$)/u',
                fn ($matches) => $matches[1] . static::lower($matches[2]),
                $value
            ) ?? $value;
        }

        return self::studlyWords($value);
    }

    /**
     * Join capitalized words, optionally lowercasing the first character.
     */
    private static function studlyWords(string $value, bool $camel = false): string
    {
        if (static::class === self::class && mb_check_encoding($value, 'ASCII')) {
            $separators = "-_\t\r\n\f\v";
            $value = strtr($value, $separators, str_repeat(' ', strlen($separators)));
            $result = str_replace(' ', '', ucwords($value));

            return $camel ? lcfirst($result) : $result;
        }

        $words = static::class === self::class
            ? self::splitWords($value, '/[-_\s]+/u')
            : self::splitWords(static::replace(['-', '_'], ' ', $value));

        $result = implode('', array_map(static::ucfirst(...), $words));

        return $camel ? static::lcfirst($result) : $result;
    }

    /**
     * Convert a value to Pascal case.
     *
     * @param bool $normalize when true, all-uppercase words (e.g. acronyms) are lowercased before conversion so "CBOR" becomes "Cbor" instead of "CBOR"
     * @return ($value is '' ? '' : string)
     */
    public static function pascal(string $value, bool $normalize = false): string
    {
        return static::studly($value, $normalize);
    }

    /**
     * Return the portion of the string specified by the start and length parameters.
     */
    public static function substr(string $string, int $start, ?int $length = null, string $encoding = 'UTF-8'): string
    {
        return mb_substr($string, $start, $length, $encoding);
    }

    /**
     * Return the number of substring occurrences.
     */
    public static function substrCount(string $haystack, string $needle, int $offset = 0, ?int $length = null): int
    {
        return substr_count(static::substr($haystack, $offset, $length), $needle);
    }

    /**
     * Replace text within a portion of a string.
     *
     * @param string|string[] $string
     * @param string|string[] $replace
     * @param int|int[] $offset
     * @param null|int|int[] $length
     * @return string|string[]
     */
    public static function substrReplace(string|array $string, string|array $replace, int|array $offset = 0, int|array|null $length = null): string|array
    {
        if (! is_array($string) && (is_array($offset) || is_array($length))) {
            return substr_replace($string, $replace, $offset, $length);
        }

        // $replace stays untyped: typing it would reject numeric and Stringable array values accepted by weak-mode scalar calls.
        $replaceSubstring = function (string $string, $replace, int $offset, ?int $length): string {
            $length ??= static::length($string);

            return mb_substr($string, 0, $offset)
                . $replace
                . mb_substr(mb_substr($string, $offset), $length);
        };

        $replacements = is_array($replace) ? array_values($replace) : null;

        if (! is_array($string)) {
            return $replaceSubstring(
                $string,
                $replacements === null ? $replace : ($replacements[0] ?? ''),
                $offset,
                $length,
            );
        }

        $offsets = is_array($offset) ? array_values($offset) : null;
        $lengths = is_array($length) ? array_values($length) : null;
        $result = [];
        $position = 0;

        foreach ($string as $index => $value) {
            $result[$index] = $replaceSubstring(
                $value,
                $replacements === null ? $replace : ($replacements[$position] ?? ''),
                $offsets === null ? $offset : ($offsets[$position] ?? 0),
                $lengths === null ? $length : ($lengths[$position] ?? null),
            );

            ++$position;
        }

        return $result;
    }

    /**
     * Swap multiple keywords in a string with other keywords.
     *
     * @param array<array-key, string> $map
     */
    public static function swap(array $map, string $subject): string
    {
        return strtr($subject, $map);
    }

    /**
     * Take the first or last {$limit} characters of a string.
     */
    public static function take(string $string, int $limit): string
    {
        if ($limit < 0) {
            return static::substr($string, $limit);
        }

        return static::substr($string, 0, $limit);
    }

    /**
     * Convert the given string to Base64 encoding.
     *
     * @return ($string is '' ? '' : string)
     */
    public static function toBase64(string $string): string
    {
        return base64_encode($string);
    }

    /**
     * Decode the given Base64 encoded string.
     *
     * @return ($strict is true ? ($string is '' ? '' : false|string) : ($string is '' ? '' : string))
     */
    public static function fromBase64(string $string, bool $strict = false): string|false
    {
        return base64_decode($string, $strict);
    }

    /**
     * Make a string's first character lowercase.
     *
     * @return ($string is '' ? '' : non-empty-string)
     */
    public static function lcfirst(string $string): string
    {
        return mb_lcfirst($string, 'UTF-8');
    }

    /**
     * Make a string's first character uppercase.
     *
     * @return ($string is '' ? '' : non-empty-string)
     */
    public static function ucfirst(string $string): string
    {
        return mb_ucfirst($string, 'UTF-8');
    }

    /**
     * Capitalize the first character of each word in a string.
     *
     * @return ($string is '' ? '' : non-empty-string)
     */
    public static function ucwords(string $string, string $separators = " \t\r\n\f\v"): string
    {
        if ($separators === '') {
            return static::ucfirst($string);
        }

        $pattern = '/(^|[' . preg_quote($separators, '/') . '])(\p{Ll})/u';

        return preg_replace_callback($pattern, function ($matches) {
            return $matches[1] . mb_strtoupper($matches[2]);
        }, $string) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Split a string into pieces by uppercase characters.
     *
     * @return ($string is '' ? array{} : string[])
     */
    public static function ucsplit(string $string): array
    {
        return self::splitWords($string, '/(?=\p{Lu})/u');
    }

    /**
     * Get the number of words a string contains.
     *
     * @return non-negative-int
     */
    public static function wordCount(string $string, ?string $characters = null): int
    {
        // @phpstan-ignore return.type (format zero returns a nonnegative word count)
        return str_word_count($string, 0, $characters);
    }

    /**
     * Wrap a string to a given number of characters.
     */
    public static function wordWrap(string $string, int $characters = 75, string $break = "\n", bool $cutLongWords = false): string
    {
        if (static::isAscii($string)) {
            return wordwrap($string, $characters, $break, $cutLongWords);
        }

        if ($break === '') {
            return wordwrap($string, $characters, $break, $cutLongWords);
        }

        $replaced = [];
        $breakToken = "\0";

        // Encode existing breaks so the native wrapper resets its line width.
        $skeleton = implode($breakToken, array_map(function ($segment) use (&$replaced) {
            return preg_replace_callback('/[\x80-\xFF][\x80-\xBF]*|[\x00\x1A]/', function ($match) use (&$replaced) {
                $replaced[] = $match[0];

                return "\x1A";
            }, $segment);
        }, explode($break, $string)));

        $index = 0;

        return implode($break, array_map(function ($segment) use (&$replaced, &$index) {
            return preg_replace_callback('/\x1A/', function () use (&$replaced, &$index) {
                return $replaced[$index++];
            }, $segment);
        }, explode($breakToken, wordwrap($skeleton, $characters, $breakToken, $cutLongWords))));
    }

    /**
     * Generate a UUID (version 4).
     */
    public static function uuid(): Uuid
    {
        return static::$uuidFactory
            ? static::factoryUuid(static::$uuidFactory)
            : Uuid::v4();
    }

    /**
     * Generate a UUID (version 7).
     */
    public static function uuid7(?DateTimeInterface $time = null): Uuid
    {
        if (static::$uuidFactory) {
            return static::factoryUuid(static::$uuidFactory);
        }

        if ($time === null) {
            return Uuid::v7();
        }

        return Uuid::fromString(UuidV7::generate($time));
    }

    /**
     * Generate a time-ordered UUID (version 7).
     */
    public static function orderedUuid(): Uuid
    {
        return static::$uuidFactory
            ? static::factoryUuid(static::$uuidFactory)
            : Uuid::v7();
    }

    /**
     * Resolve a UUID from the custom factory, coercing strings to Uuid instances.
     *
     * @param Closure(): (string|Uuid) $factory
     */
    protected static function factoryUuid(Closure $factory): Uuid
    {
        $uuid = $factory();

        return $uuid instanceof Uuid ? $uuid : Uuid::fromString((string) $uuid);
    }

    /**
     * Set the callable that will be used to generate UUIDs.
     *
     * The factory persists in a static property for the worker lifetime
     * and affects every subsequent UUID generation.
     *
     * @param null|(callable(): (string|Uuid)) $factory
     */
    #[TestsOnly]
    public static function createUuidsUsing(?callable $factory = null): void
    {
        static::$uuidFactory = $factory === null ? null : $factory(...);
    }

    /**
     * Set the sequence that will be used to generate UUIDs.
     *
     * The sequence factory persists in a static property for the worker
     * lifetime and affects every subsequent UUID generation.
     *
     * @param array<string|Uuid> $sequence
     * @param null|(callable(): (string|Uuid)) $whenMissing
     */
    #[TestsOnly]
    public static function createUuidsUsingSequence(array $sequence, ?callable $whenMissing = null): void
    {
        $next = 0;

        $whenMissing ??= function () use (&$next) {
            $factoryCache = static::$uuidFactory;

            static::$uuidFactory = null;

            try {
                $uuid = static::uuid();
            } finally {
                static::$uuidFactory = $factoryCache;
            }

            ++$next;

            return $uuid;
        };

        static::createUuidsUsing(function () use (&$next, $sequence, $whenMissing) {
            if (array_key_exists($next, $sequence)) {
                return $sequence[$next++];
            }

            return $whenMissing();
        });
    }

    /**
     * Always return the same UUID when generating new UUIDs.
     *
     * The factory persists in a static property and affects every UUID the
     * worker generates, until the callback returns when one is supplied.
     *
     * @param null|(Closure(Uuid): mixed) $callback
     */
    #[TestsOnly]
    public static function freezeUuids(?Closure $callback = null): Uuid
    {
        $uuid = Str::uuid();

        Str::createUuidsUsing(fn () => $uuid);

        if ($callback !== null) {
            try {
                $callback($uuid);
            } finally {
                Str::createUuidsNormally();
            }
        }

        return $uuid;
    }

    /**
     * Indicate that UUIDs should be created normally and not using a custom factory.
     *
     * Clears the worker-wide UUID factory; concurrent coroutines may observe
     * different UUID behavior depending on timing.
     */
    #[TestsOnly]
    public static function createUuidsNormally(): void
    {
        static::$uuidFactory = null;
    }

    /**
     * Generate a ULID.
     */
    public static function ulid(?DateTimeInterface $time = null): Ulid
    {
        if (static::$ulidFactory) {
            return call_user_func(static::$ulidFactory);
        }

        if ($time === null) {
            return new Ulid;
        }

        return new Ulid(Ulid::generate($time));
    }

    /**
     * Indicate that ULIDs should be created normally and not using a custom factory.
     *
     * Clears the worker-wide ULID factory; concurrent coroutines may observe
     * different ULID behavior depending on timing.
     */
    #[TestsOnly]
    public static function createUlidsNormally(): void
    {
        static::$ulidFactory = null;
    }

    /**
     * Set the callable that will be used to generate ULIDs.
     *
     * The factory persists in a static property for the worker lifetime
     * and affects every subsequent ULID generation.
     *
     * @param null|(callable(): Ulid) $factory
     */
    #[TestsOnly]
    public static function createUlidsUsing(?callable $factory = null): void
    {
        static::$ulidFactory = $factory === null ? null : $factory(...);
    }

    /**
     * Set the sequence that will be used to generate ULIDs.
     *
     * The sequence factory persists in a static property for the worker
     * lifetime and affects every subsequent ULID generation.
     *
     * @param Ulid[] $sequence
     * @param null|(callable(): Ulid) $whenMissing
     */
    #[TestsOnly]
    public static function createUlidsUsingSequence(array $sequence, ?callable $whenMissing = null): void
    {
        $next = 0;

        $whenMissing ??= function () use (&$next) {
            $factoryCache = static::$ulidFactory;

            static::$ulidFactory = null;

            try {
                $ulid = static::ulid();
            } finally {
                static::$ulidFactory = $factoryCache;
            }

            ++$next;

            return $ulid;
        };

        static::createUlidsUsing(function () use (&$next, $sequence, $whenMissing) {
            if (array_key_exists($next, $sequence)) {
                return $sequence[$next++];
            }

            return $whenMissing();
        });
    }

    /**
     * Always return the same ULID when generating new ULIDs.
     *
     * The factory persists in a static property and affects every ULID the
     * worker generates, until the callback returns when one is supplied.
     *
     * @param null|(Closure(Ulid): mixed) $callback
     */
    #[TestsOnly]
    public static function freezeUlids(?Closure $callback = null): Ulid
    {
        $ulid = Str::ulid();

        Str::createUlidsUsing(fn () => $ulid);

        if ($callback !== null) {
            try {
                $callback($ulid);
            } finally {
                Str::createUlidsNormally();
            }
        }

        return $ulid;
    }

    /**
     * Remove all strings from the casing caches.
     */
    #[Unsupported('Str keeps no casing caches; use StrCache for persistent casing caching.')]
    public static function flushCache(): void
    {
        throw new LogicException('Str::flushCache() is not implemented in Hypervel because Str casing caches are intentionally not used. Use StrCache for persistent casing caching.');
    }

    /**
     * Return all factory functions to their default state.
     *
     * Clears the worker-wide random string, UUID, and ULID factories,
     * affecting generation in every coroutine.
     */
    #[TestsOnly]
    public static function resetFactoryState(): void
    {
        static::createRandomStringsNormally();
        static::createUlidsNormally();
        static::createUuidsNormally();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::resetFactoryState();
        static::flushMacros();
    }
}
