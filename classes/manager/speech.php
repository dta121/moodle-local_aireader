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
 * Speech service selection for local_aireader.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\manager;

/**
 * Picks the speech service that goes with a TTS model id.
 *
 * The model id is stored on every asset, so it alone decides who speaks: there
 * is no separate provider setting that could disagree with it.
 *
 * @package local_aireader
 */
class speech {
    /**
     * Whether a model id is served by Google Cloud Text-to-Speech.
     *
     * @param string $model TTS model id.
     * @return bool
     */
    public static function is_google(string $model): bool {
        return strtolower(trim($model)) === google_client::MODEL;
    }

    /**
     * Refuse a language the model cannot speak, before anything is paid for.
     *
     * @param string $model TTS model id.
     * @param string $lang Moodle language code.
     * @throws \local_aireader\exception\api_http_error
     */
    public static function assert_language(string $model, string $lang): void {
        if (self::is_google($model)) {
            google_client::require_locale($lang);
        }
    }

    /**
     * A function that speaks one piece of text for an asset.
     *
     * @param \stdClass $asset Asset row; its model, voice and lang are used.
     * @param string $instructions Narration style prompt, for models that take one.
     * @return callable fn(string $piece): string returning mp3 bytes.
     */
    public static function synthesizer(\stdClass $asset, string $instructions): callable {
        if (self::is_google((string)$asset->model)) {
            $client = new google_client();
            return static function (string $piece) use ($client, $asset): string {
                return $client->synthesize($piece, (string)$asset->voice, (string)$asset->lang);
            };
        }
        $client = new openai_client();
        return static function (string $piece) use ($client, $asset, $instructions): string {
            return $client->synthesize($piece, $asset->model, $asset->voice, $instructions);
        };
    }
}
