<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Google Cloud Text-to-Speech client for local_aireader.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\manager;

use local_aireader\exception\api_http_error;
use local_aireader\exception\tts_input_too_long;

/**
 * Google Cloud Text-to-Speech client for the Chirp 3 HD voices.
 *
 * OpenAI removes every model served by its `/v1/audio/speech` endpoint on
 * 6 January 2027, and its named replacement is only reachable over a live
 * WebSocket session, which a cron task cannot use. Google's endpoint is a plain
 * request that returns mp3 bytes, so it fits the existing generation task.
 *
 * Narration keeps the plugin's own voice ids (marin, cedar, ...). They are part
 * of every stored asset's identity and of learners' saved choices, so they are
 * mapped to a Google voice here, at the last moment, rather than renamed.
 *
 * @package local_aireader
 */
class google_client {
    /** @var string The value of the `model` setting that selects this client. */
    public const MODEL = 'chirp3-hd';

    /** @var string Speech endpoint. Fixed: the key is only ever sent to Google. */
    private const ENDPOINT = 'https://texttospeech.googleapis.com/v1/text:synthesize';

    /** @var int Documented request limit, in bytes rather than characters. */
    public const MAX_INPUT_BYTES = 5000;

    /**
     * @var array<string,string> Plugin voice id => Google voice name.
     *
     * Each id gets its own voice, so a site that offers several still offers
     * several, and the general character (higher or lower) is kept.
     */
    private const VOICES = [
        'alloy'   => 'Achernar',
        'ash'     => 'Fenrir',
        'ballad'  => 'Iapetus',
        'cedar'   => 'Charon',
        'coral'   => 'Aoede',
        'echo'    => 'Puck',
        'fable'   => 'Algieba',
        'marin'   => 'Kore',
        'nova'    => 'Leda',
        'onyx'    => 'Orus',
        'sage'    => 'Erinome',
        'shimmer' => 'Zephyr',
        'verse'   => 'Achird',
    ];

    /** @var string[] Google voices that can also be named directly as an additional voice id. */
    private const GOOGLE_VOICES = [
        'Achernar', 'Achird', 'Algenib', 'Algieba', 'Alnilam', 'Aoede', 'Autonoe', 'Callirrhoe', 'Charon',
        'Despina', 'Enceladus', 'Erinome', 'Fenrir', 'Gacrux', 'Iapetus', 'Kore', 'Laomedeia', 'Leda', 'Orus',
        'Puck', 'Pulcherrima', 'Rasalgethi', 'Sadachbia', 'Sadaltager', 'Schedar', 'Sulafat', 'Umbriel',
        'Vindemiatrix', 'Zephyr', 'Zubenelgenubi',
    ];

    /** @var string[] The voices that exist in every locale; Russian has only these. */
    private const COMMON_VOICES = ['Aoede', 'Charon', 'Fenrir', 'Kore', 'Leda', 'Orus', 'Puck', 'Zephyr'];

    /**
     * @var array<string,string> Moodle language code => Google locale.
     *
     * Last synced with the API's voice list in December 2026.
     */
    private const LOCALES = [
        'ar'    => 'ar-XA', 'bg'    => 'bg-BG', 'bn'    => 'bn-IN', 'cs'    => 'cs-CZ', 'da'    => 'da-DK',
        'de'    => 'de-DE', 'el'    => 'el-GR', 'en'    => 'en-US', 'en_au' => 'en-AU', 'en_gb' => 'en-GB',
        'en_us' => 'en-US', 'es'    => 'es-ES', 'es_co' => 'es-US', 'es_mx' => 'es-US', 'et'    => 'et-EE',
        'fi'    => 'fi-FI', 'fr'    => 'fr-FR', 'fr_ca' => 'fr-CA', 'gu'    => 'gu-IN', 'he'    => 'he-IL',
        'hi'    => 'hi-IN', 'hr'    => 'hr-HR', 'hu'    => 'hu-HU', 'id'    => 'id-ID', 'it'    => 'it-IT',
        'ja'    => 'ja-JP', 'kn'    => 'kn-IN', 'ko'    => 'ko-KR', 'lt'    => 'lt-LT', 'lv'    => 'lv-LV',
        'ml'    => 'ml-IN', 'mr'    => 'mr-IN', 'nl'    => 'nl-NL', 'no'    => 'nb-NO', 'pa'    => 'pa-IN',
        'pl'    => 'pl-PL', 'pt'    => 'pt-BR', 'pt_br' => 'pt-BR', 'ro'    => 'ro-RO', 'ru'    => 'ru-RU',
        'sk'    => 'sk-SK', 'sl'    => 'sl-SI', 'sr'    => 'sr-RS', 'sv'    => 'sv-SE', 'sw'    => 'sw-KE',
        'ta'    => 'ta-IN', 'te'    => 'te-IN', 'th'    => 'th-TH', 'tr'    => 'tr-TR', 'uk'    => 'uk-UA',
        'ur'    => 'ur-IN', 'vi'    => 'vi-VN', 'zh_cn' => 'cmn-CN', 'zh_tw' => 'cmn-CN',
    ];

    /** @var string API key restricted to the Cloud Text-to-Speech API. */
    private $apikey;

    /**
     * Construct a client, optionally overriding the configured key.
     *
     * @param string|null $apikey
     */
    public function __construct(?string $apikey = null) {
        $this->apikey = trim($apikey ?? (string)get_config('local_aireader', 'google_api_key'));
    }

    /**
     * The Google locale that speaks a Moodle language, or null when none does.
     *
     * @param string $lang Moodle language code, e.g. 'pt_br'.
     * @return string|null e.g. 'pt-BR'.
     */
    public static function locale_for(string $lang): ?string {
        $code = strtolower(str_replace('-', '_', trim($lang)));
        return self::LOCALES[$code] ?? self::LOCALES[explode('_', $code)[0]] ?? null;
    }

    /**
     * Refuse a language Google cannot speak.
     *
     * Separate from {@see synthesize()} so the task can ask before it pays for a
     * translation nothing can read aloud. Reported as a 400 because, like one,
     * an identical retry cannot succeed.
     *
     * @param string $lang Moodle language code.
     * @return string The locale to use.
     * @throws api_http_error When the language has no Chirp 3 HD voice.
     */
    public static function require_locale(string $lang): string {
        $locale = self::locale_for($lang);
        if ($locale === null) {
            throw new api_http_error('error_google_language', 400, $lang);
        }
        return $locale;
    }

    /**
     * Full Google voice name for a plugin voice id in a locale.
     *
     * @param string $voice Plugin voice id, or a Google voice name in any case.
     * @param string $locale Google locale.
     * @return string e.g. 'en-US-Chirp3-HD-Kore'.
     * @throws api_http_error When the id is neither.
     */
    public static function voice_name(string $voice, string $locale): string {
        $key = strtolower(trim($voice));
        $name = self::VOICES[$key] ?? ucfirst($key);
        if (!in_array($name, self::GOOGLE_VOICES, true)) {
            throw new api_http_error('error_google_voice', 400, $voice);
        }
        if ($locale === 'ru-RU' && !in_array($name, self::COMMON_VOICES, true)) {
            $name = in_array($name, ['Achernar', 'Erinome'], true) ? 'Kore' : 'Charon';
        }
        return "{$locale}-Chirp3-HD-{$name}";
    }

    /**
     * Synthesize a single chunk and return raw mp3 bytes.
     *
     * There is no equivalent of OpenAI's `instructions`: these voices take the
     * text alone, so the narration style prompt is not sent.
     *
     * @param string $text Input text to read.
     * @param string $voice Plugin voice id.
     * @param string $lang Moodle language code of the text.
     * @return string Raw mp3 bytes.
     * @throws \moodle_exception On transport or API error.
     */
    public function synthesize(string $text, string $voice, string $lang): string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        if ($this->apikey === '') {
            throw new \moodle_exception('error_no_google_apikey', 'local_aireader');
        }
        $locale = self::require_locale($lang);
        $name = self::voice_name($voice, $locale);

        // Known in advance, so split without spending a request on it.
        if (strlen($text) > self::MAX_INPUT_BYTES) {
            throw new tts_input_too_long(strlen($text) . ' bytes');
        }

        $payload = json_encode([
            'input'       => ['text' => $text],
            'voice'       => ['languageCode' => $locale, 'name' => $name],
            'audioConfig' => ['audioEncoding' => 'MP3'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $curl = new \curl();
        // In a header, never the URL, so the key cannot reach a proxy or error log.
        $curl->setHeader([
            'X-Goog-Api-Key: ' . $this->apikey,
            'Content-Type: application/json',
        ]);
        $curl->setopt([
            'CURLOPT_TIMEOUT'         => 120,
            'CURLOPT_CONNECTTIMEOUT'  => 15,
            'CURLOPT_RETURNTRANSFER'  => 1,
            'CURLOPT_PROTOCOLS'       => CURLPROTO_HTTPS,
            'CURLOPT_REDIR_PROTOCOLS' => CURLPROTO_HTTPS,
        ]);
        $response = $curl->post(self::ENDPOINT, $payload);
        $info = $curl->get_info();
        return self::read_response((int)($info['http_code'] ?? 0), $response);
    }

    /**
     * Turn a response into mp3 bytes, or the exception that describes it.
     *
     * @param int $status HTTP status.
     * @param mixed $body Response body.
     * @return string Raw mp3 bytes.
     * @throws \moodle_exception
     */
    public static function read_response(int $status, $body): string {
        if ($status < 200 || $status >= 300) {
            $detail = http_guard::sanitize_error($status, $body);
            if (self::is_too_long($status, is_string($body) ? $body : '')) {
                throw new tts_input_too_long($detail);
            }
            throw new api_http_error('error_tts_http', $status, $detail);
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $audio = base64_decode((string)($decoded['audioContent'] ?? ''), true);
        if ($audio === false || $audio === '') {
            throw new \moodle_exception('error_tts_empty', 'local_aireader');
        }
        return $audio;
    }

    /**
     * Whether a rejection can be cured by sending less text at a time.
     *
     * Two limits come back as a 400: the whole input is over the byte limit, or
     * one sentence is too long. The second is common on course pages, because a
     * bulleted list without full stops reaches the API as one long sentence.
     *
     * @param int $status HTTP status.
     * @param string $body Response body.
     * @return bool
     */
    private static function is_too_long(int $status, string $body): bool {
        return $status === 400
            && (bool)preg_match('/longer than the limit of \d+ bytes|sentences? that (?:are|is) too long/i', $body);
    }
}
