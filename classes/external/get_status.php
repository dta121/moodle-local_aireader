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
 * External web service: return audio status and URL.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_aireader\manager\asset_manager;
use local_aireader\manager\content_extractor;
use local_aireader\manager\position_manager;
use local_aireader\manager\retry_backoff;
use local_aireader\manager\segment_manager;
use local_aireader\manager\storage;

/**
 * Web service: return audio status/URL for a Page or Book chapter.
 *
 * Side effect: this is also where the cache-first generation flow is anchored.
 * If a `ready` asset matching the current sourcehash exists, return it; if not,
 * (re)create the row, queue generation, and return `pending`. The browser polls.
 *
 * @package local_aireader
 */
class get_status extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid'      => new external_value(PARAM_INT, 'Course module id'),
            'module'    => new external_value(PARAM_ALPHA, 'page|book'),
            'chapterid' => new external_value(PARAM_INT, 'Book chapter id (0 for none)', VALUE_DEFAULT, 0),
            'lang'      => new external_value(PARAM_ALPHANUMEXT, 'Language code (e.g. en, es, zh_cn)', VALUE_DEFAULT, 'en'),
            'voice'     => new external_value(PARAM_ALPHANUMEXT, 'Voice id ("" for the site default)', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Return structure definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status'         => new external_value(PARAM_ALPHA, 'pending|generating|ready|error|stale'),
            'audiourl'       => new external_value(PARAM_URL, 'mp3 URL or empty', VALUE_OPTIONAL),
            'downloadurl'    => new external_value(PARAM_URL, 'Force-download mp3 URL or empty', VALUE_OPTIONAL),
            'bytesize'       => new external_value(PARAM_INT, 'Audio file size in bytes', VALUE_OPTIONAL),
            'durationsecs'   => new external_value(PARAM_INT, 'Duration in seconds', VALUE_OPTIONAL),
            'canregenerate'  => new external_value(PARAM_BOOL, 'Whether the caller may force regen'),
            'message'        => new external_value(PARAM_TEXT, 'Human-readable status'),
            'lastgenerated'  => new external_value(PARAM_INT, 'UNIX timestamp', VALUE_OPTIONAL),
            'assetid'        => new external_value(PARAM_INT, 'Asset row id (for set_position)', VALUE_OPTIONAL),
            'resumeposition' => new external_value(PARAM_INT, 'Saved playback position in seconds', VALUE_OPTIONAL),
        ]);
    }

    /**
     * Resolve current audio status for a Page or Book chapter; queue generation if missing.
     *
     * @param int $cmid Course module id.
     * @param string $module page|book
     * @param int $chapterid Book chapter id (0 for page).
     * @param string $lang Language code.
     * @param string $voice Voice id, or '' for the site default voice.
     * @return array Matches execute_returns().
     */
    public static function execute(
        int $cmid,
        string $module,
        int $chapterid = 0,
        string $lang = 'en',
        string $voice = ''
    ): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid'      => $cmid,
            'module'    => $module,
            'chapterid' => $chapterid,
            'lang'      => $lang,
            'voice'     => $voice,
        ]);

        if (!in_array($params['module'], ['page', 'book'], true)) {
            throw new \invalid_parameter_exception('Unsupported module');
        }

        // Server-side allowlist on the lang parameter. Without this any learner
        // with the listen capability could iterate ISO codes and force the plugin
        // to spend the OpenAI translation+TTS budget on hundreds of variants.
        if (!in_array($params['lang'], asset_manager::enabled_languages(), true)) {
            throw new \invalid_parameter_exception('Language not enabled on this site');
        }

        // Same allowlist treatment for the voice: every (language, voice) pair
        // is a separately billed TTS generation.
        $voice = $params['voice'] !== ''
            ? strtolower($params['voice'])
            : asset_manager::default_voice();
        if (!in_array($voice, asset_manager::enabled_voices(), true)) {
            throw new \invalid_parameter_exception('Voice not enabled on this site');
        }

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], $params['module']);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('local/aireader:listen', $context);

        $chapterid = $params['module'] === 'book' && $params['chapterid'] > 0
            ? (int)$params['chapterid']
            : null;
        if ($params['module'] === 'book' && $chapterid === null) {
            throw new \invalid_parameter_exception('chapterid required for mod_book');
        }
        if ($chapterid !== null) {
            asset_manager::assert_chapter_visible($cm, $chapterid, $context);
        }

        // Enforce the enable state server-side: the player is only injected on
        // enabled scopes, but this endpoint queues paid OpenAI generation and
        // must not trust that the client stayed inside the UI.
        asset_manager::assert_narration_available($params['module'], (int)$cm->id, $chapterid ?? 0, $context);

        $model = asset_manager::configured_model();

        $extracted = content_extractor::extract($params['module'], (int)$cm->id, $chapterid);
        $hash = asset_manager::compute_hash(
            $params['module'],
            (int)$cm->id,
            $chapterid,
            $params['lang'],
            $voice,
            $model,
            $extracted['text']
        );

        // The configured model's recording comes first, including one still being
        // made. If it has none for this text, or could not make one, a recording
        // kept from an earlier model is better than silence.
        $current = asset_manager::find_current((int)$cm->id, $chapterid, $params['lang'], $voice, $model);
        $usecurrent = $current && $current->sourcehash === $hash && $current->status !== asset_manager::STATUS_ERROR;
        $kept = $usecurrent ? null : asset_manager::find_from_other_model(
            $params['module'],
            (int)$cm->id,
            $chapterid,
            $params['lang'],
            $voice,
            $model,
            $extracted['text']
        );

        [$asset, $matched] = $kept ? [$kept, true] : asset_manager::ensure_row([
            'courseid'    => (int)$course->id,
            'cmid'        => (int)$cm->id,
            'contextid'   => (int)$context->id,
            'module'      => $params['module'],
            'instanceid'  => (int)$cm->instance,
            'chapterid'   => $chapterid,
            'lang'        => $params['lang'],
            'voice'       => $voice,
            'model'       => $model,
            'sourcehash'  => $hash,
        ]);

        if (!$matched || $asset->status !== asset_manager::STATUS_READY) {
            $queueable = [
                asset_manager::STATUS_PENDING,
                asset_manager::STATUS_STALE,
                asset_manager::STATUS_ERROR,
            ];
            if (in_array($asset->status, $queueable, true)) {
                // Not forced: an asset that keeps failing is on a cool-down, so
                // this does not re-queue the same doomed synthesis once per
                // cron cycle for as long as anyone keeps opening the page.
                asset_manager::queue_generation((int)$asset->id);
            }
        } else {
            // A ready asset with no segments is one whose alignment never
            // finished. Nothing else re-queues that: alignment is otherwise
            // only queued at the tail of a successful generation, so without
            // this the only route back is Regenerate, which re-pays for the
            // whole narration to retry the transcription.
            self::maybe_queue_alignment($asset);
        }

        $canregenerate = has_capability('local/aireader:manage', $context);

        $estimatedduration = self::estimate_duration_seconds($extracted['text']);

        if ($asset->status === asset_manager::STATUS_READY) {
            $url = storage::get_audio_url($asset);
            $downloadurl = get_config('local_aireader', 'allow_downloads') === '0'
                ? null
                : storage::get_download_url($asset);
            return [
                'status'         => 'ready',
                'audiourl'       => $url ? $url->out(false) : '',
                'downloadurl'    => $downloadurl ? $downloadurl->out(false) : '',
                'bytesize'       => (int)($asset->bytesize ?? 0),
                'durationsecs'   => (int)($asset->durationsecs ?? 0) ?: $estimatedduration,
                'canregenerate'  => $canregenerate,
                'message'        => get_string('status_ready', 'local_aireader'),
                'lastgenerated'  => (int)($asset->lastgenerated ?? 0),
                'assetid'        => (int)$asset->id,
                'resumeposition' => position_manager::get((int)$USER->id, (int)$asset->id),
            ];
        }

        $messagekey = 'status_' . $asset->status;
        $message = get_string_manager()->string_exists($messagekey, 'local_aireader')
            ? get_string($messagekey, 'local_aireader')
            : get_string('status_pending', 'local_aireader');
        // Say so when the reason nothing is happening is the cool-down rather
        // than a queue that is about to run, otherwise the player sits on
        // "Audio generation failed" with no hint that Regenerate would retry.
        if (
            $asset->status === asset_manager::STATUS_ERROR
                && !retry_backoff::may_retry(
                    $asset->retryafter === null ? null : (int)$asset->retryafter
                )
        ) {
            $message = get_string('status_cooling_down', 'local_aireader');
        }

        return [
            'status'         => $asset->status,
            'audiourl'       => '',
            'durationsecs'   => $estimatedduration,
            'canregenerate'  => $canregenerate,
            'message'        => $message,
            'lastgenerated'  => (int)($asset->lastgenerated ?? 0),
            'assetid'        => (int)$asset->id,
            'resumeposition' => 0,
        ];
    }

    /**
     * Re-queue alignment for a ready asset that has none.
     *
     * Kept cheap for the common case: the config check and the cool-down come
     * from values already in hand, so the segment lookup only runs for assets
     * where alignment is actually expected and not backed off.
     *
     * @param \stdClass $asset Ready asset row.
     */
    private static function maybe_queue_alignment(\stdClass $asset): void {
        if (!get_config('local_aireader', 'enable_alignment')) {
            return;
        }
        $retryafter = $asset->alignretryafter ?? null;
        if (!retry_backoff::may_retry($retryafter === null ? null : (int)$retryafter)) {
            return;
        }
        if (segment_manager::has_for_asset((int)$asset->id)) {
            return;
        }
        asset_manager::queue_alignment((int)$asset->id);
    }

    /**
     * Rough audio-duration estimate from cleaned source text.
     *
     * Used to fill the "~6 min listen" hint shown before audio is generated.
     * Treats the input as Latin-script prose at ~150 wpm; falls back to
     * mb_strlen/5 for CJK-style content where str_word_count under-counts.
     *
     * @param string $cleantext
     * @return int Estimated seconds.
     */
    private static function estimate_duration_seconds(string $cleantext): int {
        $words = str_word_count($cleantext);
        if ($words === 0) {
            $words = (int)max(1, round(mb_strlen($cleantext) / 5));
        }
        return (int)max(1, round($words * 60 / 150));
    }
}
