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
 * External web service: queue regeneration of audio for a Page or Book chapter.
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

/**
 * Web service: mark any current asset stale and queue a fresh generation.
 *
 * @package local_aireader
 */
class request_regen extends external_api {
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
            'status'  => new external_value(PARAM_ALPHA, 'pending|generating|ready|error|stale'),
            'queued'  => new external_value(PARAM_BOOL, 'Whether a generation task was queued'),
            'message' => new external_value(PARAM_TEXT, 'Human-readable status'),
        ]);
    }

    /**
     * Queue regeneration of audio for a Page or Book chapter variant.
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
        if ($params['module'] === 'page' && $params['chapterid'] !== 0) {
            throw new \invalid_parameter_exception('chapterid must be 0 for mod_page');
        }
        if ($params['module'] === 'book' && $params['chapterid'] <= 0) {
            throw new \invalid_parameter_exception('chapterid required for mod_book');
        }
        if (!in_array($params['lang'], asset_manager::enabled_languages(), true)) {
            throw new \invalid_parameter_exception('Language not enabled on this site');
        }
        $voice = $params['voice'] !== ''
            ? strtolower($params['voice'])
            : asset_manager::default_voice();
        if (!in_array($voice, asset_manager::enabled_voices(), true)) {
            throw new \invalid_parameter_exception('Voice not enabled on this site');
        }

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], $params['module']);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('local/aireader:manage', $context);

        $chapterid = $params['module'] === 'book' ? (int)$params['chapterid'] : null;
        if ($chapterid !== null) {
            asset_manager::assert_chapter_visible($cm, $chapterid, $context);
        }

        // The caller holds the manage capability, so per-scope overrides pass;
        // this still enforces the plugin master switch and per-module switches,
        // which turn narration off for everyone.
        asset_manager::assert_narration_available($params['module'], (int)$cm->id, $chapterid ?? 0, $context);

        $model = asset_manager::configured_model();

        $existing = asset_manager::find_current(
            (int)$cm->id,
            $chapterid,
            $params['lang'],
            $voice,
            $model
        );

        // The page may be playing a recording kept from an earlier model. Give
        // the configured model a row of its own, so Regenerate replaces it.
        if (!$existing) {
            $text = content_extractor::extract($params['module'], (int)$cm->id, $chapterid)['text'];
            $kept = asset_manager::find_from_other_model(
                $params['module'],
                (int)$cm->id,
                $chapterid,
                $params['lang'],
                $voice,
                $model,
                $text
            );
            if ($kept) {
                [$existing] = asset_manager::ensure_row([
                    'courseid'   => (int)$course->id,
                    'cmid'       => (int)$cm->id,
                    'contextid'  => (int)$context->id,
                    'module'     => $params['module'],
                    'instanceid' => (int)$cm->instance,
                    'chapterid'  => $chapterid,
                    'lang'       => $params['lang'],
                    'voice'      => $voice,
                    'model'      => $model,
                    'sourcehash' => asset_manager::compute_hash(
                        $params['module'],
                        (int)$cm->id,
                        $chapterid,
                        $params['lang'],
                        $voice,
                        $model,
                        $text
                    ),
                ]);
            }
        }

        if ($existing) {
            // Status first, task second. A task row is runnable the moment it
            // is inserted and generate_audio() leaves a ready asset alone, so
            // a cron worker that claimed the row before the status changed
            // would finish having done nothing, and this request would then
            // leave the asset on "pending" for a job that has already gone.
            asset_manager::update_status((int)$existing->id, asset_manager::STATUS_PENDING);

            // Forced: this is a manager deliberately asking for the work, so it
            // ignores the failure cool-down that holds back automatic
            // re-queueing from page views. It is still subject to Moodle's own
            // duplicate-payload check.
            if (!asset_manager::queue_generation((int)$existing->id, true)) {
                // A task with this payload is already queued. Leaving the asset
                // on "pending" would take a failed narration off the dashboard
                // and replace the only signal the admin has with a wait that
                // nothing is going to end, so put the status back and say so.
                asset_manager::revert_pending_status((int)$existing->id, (string)$existing->status);
                return [
                    'status'  => (string)$existing->status,
                    'queued'  => false,
                    'message' => get_string('status_already_queued', 'local_aireader'),
                ];
            }
            return [
                'status'  => asset_manager::STATUS_PENDING,
                'queued'  => true,
                'message' => get_string('status_pending', 'local_aireader'),
            ];
        }

        return [
            'status'  => asset_manager::STATUS_PENDING,
            'queued'  => false,
            'message' => get_string('status_pending', 'local_aireader'),
        ];
    }
}
