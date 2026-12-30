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
 * Tests for the Google speech client.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\manager;

use local_aireader\exception\api_http_error;
use local_aireader\exception\tts_input_too_long;
use local_aireader\task\failure_policy;

/**
 * Tests for {@see google_client} and {@see speech}. Offline: responses are the ones the API really returned.
 *
 * @coversDefaultClass \local_aireader\manager\google_client
 */
final class google_client_test extends \advanced_testcase {
    /**
     * Languages map to locales, with regional variants falling back to their base.
     *
     * @covers ::locale_for
     */
    public function test_locales(): void {
        $this->assertSame('en-US', google_client::locale_for('en'));
        $this->assertSame('pt-BR', google_client::locale_for('PT-br'));
        $this->assertSame('de-DE', google_client::locale_for('de_ch'));
        $this->assertNull(google_client::locale_for('af'));
        $this->assertNull(google_client::locale_for(''));
    }

    /**
     * The README names the languages that cannot be spoken; this keeps it true.
     *
     * @covers ::locale_for
     */
    public function test_the_documented_gaps_are_the_real_ones(): void {
        $gaps = array_filter(
            array_keys(openai_translator::supported_languages()),
            static fn(string $code): bool => google_client::locale_for($code) === null
        );
        $this->assertEqualsCanonicalizing(
            ['af', 'hy', 'az', 'be', 'bs', 'ca', 'gl', 'is', 'kk', 'mk', 'ms', 'mi', 'ne', 'fa', 'tl', 'cy'],
            $gaps
        );
    }

    /**
     * Every voice the player can offer has a Google voice of its own.
     *
     * @covers ::voice_name
     */
    public function test_every_offered_voice_maps_to_a_different_voice(): void {
        $names = [];
        foreach (array_keys(openai_client::supported_voices()) as $id) {
            $names[] = google_client::voice_name($id, 'en-US');
        }
        $this->assertCount(13, array_unique($names));
        $this->assertSame('en-US-Chirp3-HD-Kore', google_client::voice_name('Marin', 'en-US'));
        $this->assertSame('fr-FR-Chirp3-HD-Sulafat', google_client::voice_name('sulafat', 'fr-FR'));
    }

    /**
     * Russian has eight voices, so the others borrow one it does have.
     *
     * @covers ::voice_name
     */
    public function test_russian_uses_only_voices_it_has(): void {
        $this->assertSame('ru-RU-Chirp3-HD-Kore', google_client::voice_name('sage', 'ru-RU'));
        $this->assertSame('ru-RU-Chirp3-HD-Charon', google_client::voice_name('verse', 'ru-RU'));
        $this->assertSame('ru-RU-Chirp3-HD-Aoede', google_client::voice_name('coral', 'ru-RU'));
    }

    /**
     * An unknown voice or language ends the task instead of being retried.
     *
     * @covers ::voice_name
     * @covers ::require_locale
     */
    public function test_unknown_voice_and_language_are_permanent_failures(): void {
        foreach (
            [
                static fn() => google_client::voice_name('nosuchvoice', 'en-US'),
                static fn() => google_client::require_locale('af'),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('Expected a refusal');
            } catch (api_http_error $e) {
                $this->assertTrue(failure_policy::is_terminal($e, 12));
            }
        }
    }

    /**
     * Text over the byte limit is refused locally, so the splitter can halve it for free.
     *
     * @covers ::synthesize
     */
    public function test_oversized_text_is_refused_before_any_request(): void {
        $client = new google_client('unused');
        $this->expectException(tts_input_too_long::class);
        $client->synthesize(str_repeat('न', 1700), 'marin', 'hi');
    }

    /**
     * Without a key nothing is sent.
     *
     * @covers ::synthesize
     */
    public function test_missing_key(): void {
        $this->expectExceptionMessage(get_string('error_no_google_apikey', 'local_aireader'));
        (new google_client(' '))->synthesize('Hello.', 'marin', 'en');
    }

    /**
     * Both length rejections ask for a split; other rejections do not.
     *
     * @covers ::read_response
     */
    public function test_which_rejections_are_about_length(): void {
        $toolong = [
            'Either input.text or input.ssml is longer than the limit of 5000 bytes. This limit is different from quotas.',
            'This request contains sentences that are too long. Consider splitting up long sentences with sentence ending '
                . 'punctuation e.g. periods. Sentence starting with: "and t" is too long.',
        ];
        foreach ($toolong as $message) {
            try {
                google_client::read_response(400, json_encode(['error' => ['message' => $message]]));
                $this->fail('Expected a refusal');
            } catch (tts_input_too_long $e) {
                $this->assertSame(400, $e->status);
            }
        }
        foreach ([[400, 'API key not valid.'], [403, 'Permission denied'], [429, 'Quota exceeded']] as [$status, $message]) {
            try {
                google_client::read_response($status, json_encode(['error' => ['message' => $message]]));
                $this->fail('Expected a refusal');
            } catch (api_http_error $e) {
                $this->assertNotInstanceOf(tts_input_too_long::class, $e);
                $this->assertSame($status === 429, api_http_error::retryable($e->status));
            }
        }
    }

    /**
     * Audio comes back decoded, and an empty answer is an error rather than a silent file.
     *
     * @covers ::read_response
     */
    public function test_reads_audio(): void {
        $this->assertSame('mp3', google_client::read_response(200, json_encode(['audioContent' => base64_encode('mp3')])));
        $this->expectExceptionMessage(get_string('error_tts_empty', 'local_aireader'));
        google_client::read_response(200, '{}');
    }

    /**
     * The model alone decides which service speaks.
     *
     * @covers \local_aireader\manager\speech::is_google
     * @covers \local_aireader\manager\speech::assert_language
     */
    public function test_model_selects_the_service(): void {
        $this->assertTrue(speech::is_google(' Chirp3-HD '));
        $this->assertFalse(speech::is_google('gpt-4o-mini-tts'));
        speech::assert_language('gpt-4o-mini-tts', 'af');
        $this->expectException(api_http_error::class);
        speech::assert_language('chirp3-hd', 'af');
    }
}
