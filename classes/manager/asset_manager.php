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
 * Asset row lifecycle helpers for local_aireader.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\manager;

use core\task\manager as task_manager;
use local_aireader\task\align_audio;
use local_aireader\task\generate_audio;

/**
 * Lifecycle for local_aireader_asset rows and the files they own.
 *
 * @package local_aireader
 */
class asset_manager {
    /** Pending generation. */
    public const STATUS_PENDING = 'pending';
    /** Generation in progress. */
    public const STATUS_GENERATING = 'generating';
    /** Ready to play. */
    public const STATUS_READY = 'ready';
    /** Generation failed. */
    public const STATUS_ERROR = 'error';
    /** Stale - content changed; superseded by a new row. */
    public const STATUS_STALE = 'stale';

    /** Default hard cap (characters) on cleaned narration text per asset. */
    public const DEFAULT_MAX_NARRATION_CHARS = 50000;

    /**
     * Resolve the configured hard cap on cleaned narration text length.
     *
     * @return int Max characters allowed before generation is refused. 0 disables.
     */
    public static function max_narration_chars(): int {
        $value = (int)get_config('local_aireader', 'max_narration_chars');
        if ($value <= 0) {
            return self::DEFAULT_MAX_NARRATION_CHARS;
        }
        return $value;
    }

    /**
     * Throw a capability exception if the chapter is hidden and the caller
     * lacks `mod/book:viewhiddenchapters` on the supplied module context.
     *
     * Centralized so `get_status`, `request_regen`, and the pluginfile handler
     * share one gate. Book chapters carry their own visibility flag separate
     * from cm-level uservisible, so cm-level access alone is not enough.
     *
     * Accepts either a raw cm record (`stdClass` from
     * `get_coursemodule_from_id`) or a `cm_info` (as returned by
     * `get_course_and_cm_from_cmid`); both expose the `instance` property
     * we need to scope the chapter lookup to the right book.
     *
     * @param \cm_info|\stdClass $cm Course module record or cm_info.
     * @param int $chapterid Book chapter id.
     * @param \context_module $context Module context for the capability check.
     * @throws \required_capability_exception When the chapter is hidden and
     *                                        the caller lacks the override cap.
     * @throws \dml_exception When the chapter does not belong to the cm's book.
     */
    public static function assert_chapter_visible(
        \cm_info|\stdClass $cm,
        int $chapterid,
        \context_module $context
    ): void {
        global $DB;
        if ($chapterid <= 0) {
            return;
        }
        $chapter = $DB->get_record(
            'book_chapters',
            ['id' => $chapterid, 'bookid' => $cm->instance],
            'id, hidden',
            MUST_EXIST
        );
        if (!empty($chapter->hidden) && !has_capability('mod/book:viewhiddenchapters', $context)) {
            throw new \required_capability_exception(
                $context,
                'mod/book:viewhiddenchapters',
                'nopermissions',
                ''
            );
        }
    }

    /**
     * Re-check visibility for an already-created asset row.
     *
     * Asset-id web service calls do not receive the source chapter id directly,
     * so they must derive it from the asset before returning derived content
     * such as transcripts or accepting playback positions.
     *
     * @param \stdClass $asset Asset row.
     * @param \context_module $context Module context already validated by the caller.
     * @throws \invalid_parameter_exception When the asset no longer belongs to
     *                                      the supplied context.
     * @throws \required_capability_exception When the asset is a hidden Book
     *                                        chapter and the caller cannot view it.
     */
    public static function assert_asset_visible(\stdClass $asset, \context_module $context): void {
        $module = (string)($asset->module ?? '');
        if (!in_array($module, ['page', 'book'], true)) {
            throw new \invalid_parameter_exception('Unsupported asset module');
        }

        $sourcecm = get_coursemodule_from_id($module, (int)$asset->cmid, (int)$asset->courseid, false, MUST_EXIST);
        if ((int)$sourcecm->id !== (int)$context->instanceid || (int)$asset->contextid !== (int)$context->id) {
            throw new \invalid_parameter_exception('Asset context mismatch');
        }

        if ($module === 'book' && !empty($asset->chapterid)) {
            self::assert_chapter_visible($sourcecm, (int)$asset->chapterid, $context);
        } else if ($module !== 'book' && !empty($asset->chapterid)) {
            throw new \invalid_parameter_exception('Asset chapter mismatch');
        }
    }

    /**
     * Whether narration is actually available for a scope, mirroring the gates
     * the player-injection hook applies before showing any UI.
     *
     * The web services and the pluginfile handler must enforce this server-side:
     * relying on the player simply not being rendered would let any user with
     * the listen capability call the AJAX endpoints directly and queue paid
     * OpenAI generation (or stream audio/transcripts) for scopes where narration
     * is switched off.
     *
     * Gate order matches {@see \local_aireader\hook_callbacks::inject_player()}:
     * the plugin master switch and the per-module switch turn narration off for
     * everyone (including managers); a per-activity/chapter override only turns
     * it off for users without `local/aireader:manage`, who need continued
     * access to re-enable and verify narration.
     *
     * @param string $module Module name (page or book).
     * @param int $cmid Course module id.
     * @param int $chapterid Book chapter id, or 0 for activity scope.
     * @param \context_module $context Module context for the manage check.
     * @return bool
     */
    public static function is_narration_available(
        string $module,
        int $cmid,
        int $chapterid,
        \context_module $context
    ): bool {
        if (!get_config('local_aireader', 'enabled')) {
            return false;
        }
        $globalkey = $module === 'book' ? 'enable_book' : 'enable_page';
        if (!get_config('local_aireader', $globalkey)) {
            return false;
        }
        if (override_manager::is_enabled($cmid, $chapterid, $module)) {
            return true;
        }
        return has_capability('local/aireader:manage', $context);
    }

    /**
     * Throw when narration is not available for the scope.
     *
     * @param string $module Module name (page or book).
     * @param int $cmid Course module id.
     * @param int $chapterid Book chapter id, or 0 for activity scope.
     * @param \context_module $context Module context for the manage check.
     * @throws \moodle_exception When narration is disabled at this scope.
     */
    public static function assert_narration_available(
        string $module,
        int $cmid,
        int $chapterid,
        \context_module $context
    ): void {
        if (!self::is_narration_available($module, $cmid, $chapterid, $context)) {
            throw new \moodle_exception('error_narration_disabled', 'local_aireader');
        }
    }

    /**
     * The TTS model new recordings are made with.
     *
     * @return string Model id.
     */
    public static function configured_model(): string {
        return trim((string)get_config('local_aireader', 'model')) ?: google_client::MODEL;
    }

    /**
     * Compute the canonical source hash for the (cm, chapter, voice, model, lang) variant.
     *
     * @param string $module Module name.
     * @param int $cmid Course module id.
     * @param int|null $chapterid Book chapter id, or null/0 for no chapter.
     * @param string $lang Language code.
     * @param string $voice Voice name.
     * @param string $model Model id.
     * @param string $cleantext Extracted narration-ready text.
     * @return string 64-char hex SHA256.
     */
    public static function compute_hash(
        string $module,
        int $cmid,
        ?int $chapterid,
        string $lang,
        string $voice,
        string $model,
        string $cleantext
    ): string {
        $payload = implode('|', [
            $module,
            (string)$cmid,
            $chapterid === null || $chapterid <= 0 ? '' : (string)$chapterid,
            $lang,
            $voice,
            $model,
            $cleantext,
        ]);
        return hash('sha256', $payload);
    }

    /**
     * Normalise the nullable historical chapter id representation.
     *
     * Fresh rows store 0 for Page/no-chapter assets so the unique variant index
     * is portable and actually prevents duplicate Page assets.
     *
     * @param int|null $chapterid Raw chapter id.
     * @return int Positive Book chapter id, or 0 for Page/no chapter.
     */
    private static function normalise_chapterid(?int $chapterid): int {
        return $chapterid !== null && $chapterid > 0 ? $chapterid : 0;
    }

    /**
     * Look up the newest asset row for the requested variant.
     *
     * @param int $cmid Course module id.
     * @param int|null $chapterid Book chapter id, or null/0 for non-book modules.
     * @param string $lang Language code.
     * @param string $voice Voice name.
     * @param string $model Model id.
     * @return \stdClass|null The most recent matching asset row, or null.
     */
    public static function find_current(
        int $cmid,
        ?int $chapterid,
        string $lang,
        string $voice,
        string $model
    ): ?\stdClass {
        global $DB;
        $chapterid = self::normalise_chapterid($chapterid);
        $params = [
            'cmid'      => $cmid,
            'chapterid' => $chapterid,
            'lang'      => $lang,
            'voice'     => $voice,
            'model'     => $model,
        ];
        $sql = "SELECT * FROM {local_aireader_asset}
                 WHERE cmid = :cmid
                   AND chapterid = :chapterid
                   AND lang = :lang
                   AND voice = :voice
                   AND model = :model
              ORDER BY timemodified DESC";
        $rows = $DB->get_records_sql($sql, $params, 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * A finished recording of exactly this text, made by a different TTS model.
     *
     * The model id is part of an asset's identity, so changing the setting would
     * otherwise orphan every recording on the site and pay to make each one
     * again the next time its page is opened. A recording does not get worse
     * because the model that made it was replaced (or shut down), so it stays in
     * use until the text changes or someone regenerates it.
     *
     * Rows marked stale count too: saving an activity marks them without looking
     * at the text. One whose text still matches is put back to ready.
     *
     * @param string $module Module name.
     * @param int $cmid Course module id.
     * @param int|null $chapterid Book chapter id, or null for non-book modules.
     * @param string $lang Language code.
     * @param string $voice Voice id.
     * @param string $model The model now configured.
     * @param string $cleantext Extracted narration-ready text.
     * @return \stdClass|null
     */
    public static function find_from_other_model(
        string $module,
        int $cmid,
        ?int $chapterid,
        string $lang,
        string $voice,
        string $model,
        string $cleantext
    ): ?\stdClass {
        global $DB;
        $rows = $DB->get_records_select(
            'local_aireader_asset',
            'cmid = :cmid AND chapterid = :chapterid AND lang = :lang AND voice = :voice AND model <> :model
                AND status IN (:ready, :stale) AND lastgenerated IS NOT NULL',
            [
                'cmid'      => $cmid,
                'chapterid' => self::normalise_chapterid($chapterid),
                'lang'      => $lang,
                'voice'     => $voice,
                'model'     => $model,
                'ready'     => self::STATUS_READY,
                'stale'     => self::STATUS_STALE,
            ],
            'lastgenerated DESC, id DESC'
        );
        foreach ($rows as $row) {
            $hash = self::compute_hash($module, $cmid, $chapterid, $lang, $voice, (string)$row->model, $cleantext);
            if ($hash !== $row->sourcehash || !storage::get_audio_url($row)) {
                continue;
            }
            $row->lastrequested = time();
            $row->status = self::STATUS_READY;
            $DB->update_record('local_aireader_asset', (object)[
                'id'            => $row->id,
                'status'        => $row->status,
                'lastrequested' => $row->lastrequested,
            ]);
            return $row;
        }
        return null;
    }

    /**
     * Mark other models' recordings of the same narration stale.
     *
     * Called once the current model has a recording. Without it both would stay
     * ready, and a course download would contain the page twice. The normal
     * stale clean-up deletes them after its retention period.
     *
     * @param \stdClass $asset The asset that has just been generated.
     */
    public static function retire_other_models(\stdClass $asset): void {
        global $DB;
        $select = 'cmid = :cmid AND chapterid = :chapterid AND lang = :lang AND voice = :voice
            AND model <> :model AND status = :ready';
        $params = [
            'cmid'      => (int)$asset->cmid,
            'chapterid' => (int)$asset->chapterid,
            'lang'      => (string)$asset->lang,
            'voice'     => (string)$asset->voice,
            'model'     => (string)$asset->model,
            'ready'     => self::STATUS_READY,
        ];
        // The timestamp first: retention counts from now, not from when it was made.
        $DB->set_field_select('local_aireader_asset', 'timemodified', time(), $select, $params);
        $DB->set_field_select('local_aireader_asset', 'status', self::STATUS_STALE, $select, $params);
    }

    /**
     * Fetch an asset row by id.
     *
     * @param int $id Asset id.
     * @return \stdClass|null
     */
    public static function get_by_id(int $id): ?\stdClass {
        global $DB;
        $row = $DB->get_record('local_aireader_asset', ['id' => $id]);
        return $row ?: null;
    }

    /**
     * Ensure a row exists for this variant, either reusing the current one or
     * creating a fresh pending row when the hash changed.
     *
     * @param array $fields Keys: courseid, cmid, contextid, module, instanceid,
     *                      chapterid, lang, voice, model, sourcehash.
     * @return array Tuple [\stdClass $asset, bool $existed_with_matching_hash].
     */
    public static function ensure_row(array $fields): array {
        global $DB;
        $chapterid = self::normalise_chapterid($fields['chapterid'] ?? null);
        $lockkey = sha1(implode('|', [
            (string)$fields['cmid'],
            (string)$chapterid,
            (string)$fields['lang'],
            (string)$fields['voice'],
            (string)$fields['model'],
        ]));
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_aireader_asset');
        $lock = $lockfactory->get_lock($lockkey, 10);
        if (!$lock) {
            throw new \moodle_exception('error_asset_lock_timeout', 'local_aireader');
        }

        try {
            $existing = self::find_current(
                $fields['cmid'],
                $chapterid,
                $fields['lang'],
                $fields['voice'],
                $fields['model']
            );

            $now = time();

            if ($existing && $existing->sourcehash === $fields['sourcehash']) {
                $DB->set_field('local_aireader_asset', 'lastrequested', $now, ['id' => $existing->id]);
                $existing->lastrequested = $now;
                return [$existing, true];
            }

            if ($existing) {
                $DB->set_field('local_aireader_asset', 'status', self::STATUS_STALE, ['id' => $existing->id]);
            }

            $row = (object)[
                'courseid'      => $fields['courseid'],
                'cmid'          => $fields['cmid'],
                'contextid'     => $fields['contextid'],
                'module'        => $fields['module'],
                'instanceid'    => $fields['instanceid'],
                'chapterid'     => $chapterid,
                'lang'          => $fields['lang'],
                'voice'         => $fields['voice'],
                'model'         => $fields['model'],
                'sourcehash'    => $fields['sourcehash'],
                'status'        => self::STATUS_PENDING,
                'fileid'        => null,
                'bytesize'      => null,
                'durationsecs'  => null,
                'lasterror'     => null,
                'timecreated'   => $now,
                'timemodified'  => $now,
                'lastgenerated' => null,
                'lastrequested' => $now,
            ];
            $row->id = $DB->insert_record('local_aireader_asset', $row);
            return [$row, false];
        } finally {
            $lock->release();
        }
    }

    /**
     * Update an asset's status and optional error string.
     *
     * Moving to `error` also advances the asset's own retry cool-down. The task
     * row is deleted the moment a failure is judged permanent (otherwise it
     * blocks every later re-queue), so the asset row is the only place left to
     * record "this has been failing; stop paying to find out again on every
     * page view". See {@see retry_backoff}. Reaching `ready` clears it.
     *
     * @param int $id Asset id.
     * @param string $status One of the STATUS_* constants.
     * @param string|null $error Optional error message to record.
     */
    public static function update_status(int $id, string $status, ?string $error = null): void {
        global $DB;
        $update = (object)[
            'id'           => $id,
            'status'       => $status,
            'timemodified' => time(),
        ];
        if ($error !== null) {
            $update->lasterror = $error;
        }
        if ($status === self::STATUS_ERROR) {
            $current = $DB->get_field('local_aireader_asset', 'failcount', ['id' => $id]);
            $failcount = (int)$current + 1;
            $update->failcount = $failcount;
            $update->retryafter = retry_backoff::next_attempt_time($failcount, $update->timemodified);
        }
        if ($status === self::STATUS_READY) {
            $update->lastgenerated = $update->timemodified;
            $update->lasterror = null;
            $update->failcount = 0;
            $update->retryafter = null;
        }
        $DB->update_record('local_aireader_asset', $update);
    }

    /**
     * Record an alignment failure without disturbing the narration.
     *
     * Alignment is an enhancement: the mp3 plays fine without it, so the asset
     * stays `ready` and nothing about playback changes. But the failure used to
     * be written nowhere at all, `align_audio` only called `mtrace()`, so once
     * the task row went away the only evidence was task_log output, pruned
     * after `task_logretention` days. Putting it on the asset keeps it on the
     * report, and the cool-down stops a deterministic alignment failure being
     * retried on every page view for the rest of the asset's life.
     *
     * @param int $id Asset id.
     * @param string $error Message to store.
     */
    public static function record_alignment_failure(int $id, string $error): void {
        global $DB;
        $current = $DB->get_field('local_aireader_asset', 'alignfailcount', ['id' => $id]);
        if ($current === false) {
            return;
        }
        $failcount = (int)$current + 1;
        $DB->update_record('local_aireader_asset', (object)[
            'id'              => $id,
            'lasterror'       => $error,
            'alignfailcount'  => $failcount,
            'alignretryafter' => retry_backoff::next_attempt_time($failcount),
        ]);
    }

    /**
     * Clear the alignment cool-down and error after a successful alignment.
     *
     * `lasterror` goes too. Alignment only runs on a ready asset, and reaching
     * ready already cleared any generation error, so whatever is in the field
     * at this point was written by {@see record_alignment_failure()} and is
     * now stale. The report shows `lasterror` for ready rows, so leaving it
     * would flag a fully aligned narration as failed indefinitely.
     *
     * @param int $id Asset id.
     */
    public static function clear_alignment_failure(int $id): void {
        global $DB;
        $DB->update_record('local_aireader_asset', (object)[
            'id'              => $id,
            'lasterror'       => null,
            'alignfailcount'  => 0,
            'alignretryafter' => null,
        ]);
    }

    /**
     * Put an asset that was just moved to pending back on its previous status.
     *
     * For {@see \local_aireader\external\request_regen}, which moves the asset
     * to pending before queueing so a cron worker can never see a runnable task
     * against a still-ready asset, and has to undo that when Moodle refuses the
     * task as a duplicate. A plain field write rather than {@see update_status()},
     * which would count a restored `error` as a fresh failure and extend the
     * cool-down. Conditional on the row still being pending, so a run that
     * finished in the meantime is not overwritten with a stale status.
     *
     * @param int $id Asset id.
     * @param string $status The status to restore.
     */
    public static function revert_pending_status(int $id, string $status): void {
        global $DB;
        $DB->set_field_select(
            'local_aireader_asset',
            'status',
            $status,
            'id = :id AND status = :pending',
            ['id' => $id, 'pending' => self::STATUS_PENDING]
        );
    }

    /**
     * Mark an asset as ready and record the stored file metadata.
     *
     * @param int $id Asset id.
     * @param int $fileid files.id of the stored mp3.
     * @param int $bytesize File size in bytes.
     * @param int|null $duration Duration in seconds, or null if unknown.
     * @param int|null $inputchars Narration character count sent to the model,
     *                             or null if unknown. Basis for cost estimation.
     */
    public static function record_generated(
        int $id,
        int $fileid,
        int $bytesize,
        ?int $duration,
        ?int $inputchars = null
    ): void {
        global $DB;
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('local_aireader_asset', (object)[
            'id'            => $id,
            'fileid'        => $fileid,
            's3objectid'    => null,
            's3retryafter'  => null,
            's3lasterror'   => null,
            'bytesize'      => $bytesize,
            'durationsecs'  => $duration,
            'inputchars'    => $inputchars,
            'status'        => self::STATUS_READY,
            'lasterror'     => null,
            'timemodified'  => $now,
            'lastgenerated' => $now,
            // Fresh audio: both cool-downs start over. The new mp3 is different
            // bytes, so a previous "Whisper returns no segments for this" says
            // nothing about it.
            'failcount'       => 0,
            'retryafter'      => null,
            'alignfailcount'  => 0,
            'alignretryafter' => null,
        ]);
        s3_storage::retire($id);
        $transaction->allow_commit();
    }

    /**
     * Queue a generation ad hoc task for an asset id.
     *
     * Returns false when the work was not scheduled, for either of two reasons.
     * Moodle declines when a task with this exact payload is already on the
     * queue, that check ignores how many attempts the existing row has left,
     * so a row that has already given up still suppresses the new one. And this
     * method declines while the asset is inside its own failure cool-down,
     * which is what stops an automatic caller re-queueing a deterministic
     * failure once per cron cycle forever ({@see retry_backoff}).
     *
     * Callers that report an outcome to a user must not treat false as success,
     * or an admin pressing Regenerate is told work was scheduled when nothing
     * was.
     *
     * @param int $assetid
     * @param bool $force True for a deliberate human request (Regenerate),
     *                    which ignores the cool-down. Automatic callers such as
     *                    `get_status` must leave this false.
     * @return bool True when a new task row was actually created.
     */
    public static function queue_generation(int $assetid, bool $force = false): bool {
        if (!$force && !self::may_queue($assetid, 'retryafter')) {
            return false;
        }
        $task = new generate_audio();
        $task->set_custom_data(['assetid' => $assetid]);
        return task_manager::queue_adhoc_task($task, true) !== false;
    }

    /**
     * Queue an alignment ad hoc task for an asset id.
     *
     * Until this existed, `generate_audio` was the only place alignment was
     * ever queued, at the tail of a successful synthesis run. So an asset whose
     * alignment failed was stranded: it is `ready`, `get_status` does not
     * re-queue `ready` assets, and the only way back was Regenerate, which
     * re-pays for a full TTS synthesis of the whole page just to get a second
     * shot at the alignment.
     *
     * @param int $assetid
     * @param bool $force True to ignore the alignment cool-down.
     * @return bool True when a new task row was actually created.
     */
    public static function queue_alignment(int $assetid, bool $force = false): bool {
        if (!$force && !self::may_queue($assetid, 'alignretryafter')) {
            return false;
        }
        $task = new align_audio();
        $task->set_custom_data(['assetid' => $assetid]);
        return task_manager::queue_adhoc_task($task, true) !== false;
    }

    /**
     * Whether the asset's cool-down for this kind of work has expired.
     *
     * A missing asset returns true so the caller's own not-found handling runs
     * instead of this silently swallowing the call.
     *
     * @param int $assetid Asset id.
     * @param string $field Either 'retryafter' or 'alignretryafter'.
     * @return bool
     */
    private static function may_queue(int $assetid, string $field): bool {
        global $DB;
        $value = $DB->get_field('local_aireader_asset', $field, ['id' => $assetid]);
        if ($value === false) {
            return true;
        }
        return retry_backoff::may_retry($value === null ? null : (int)$value);
    }

    /**
     * Lift the automatic-requeue cool-down on a set of assets.
     *
     * For the recovery CLI: an operator who has just cleared a dead task row
     * wants the work to be re-queued by the next page view, not held back for
     * up to a day by a cool-down set before the row died. The failure counts
     * are deliberately left in place, so if the work fails again the backoff
     * resumes where it left off rather than restarting at an hour.
     *
     * @param int[] $assetids Asset ids.
     * @return int Number of asset rows updated.
     */
    public static function clear_retry_cooldowns(array $assetids): int {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $assetids))));
        if (!$ids) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $count = $DB->count_records_select('local_aireader_asset', "id {$insql}", $params);
        $DB->set_field_select('local_aireader_asset', 'retryafter', null, "id {$insql}", $params);
        $DB->set_field_select('local_aireader_asset', 'alignretryafter', null, "id {$insql}", $params);
        return $count;
    }

    /**
     * Mark all non-stale assets for a course module as stale.
     *
     * @param int $cmid
     */
    public static function mark_cm_stale(int $cmid): void {
        global $DB;
        $DB->set_field_select(
            'local_aireader_asset',
            'status',
            self::STATUS_STALE,
            'cmid = :cmid AND status <> :stale',
            ['cmid' => $cmid, 'stale' => self::STATUS_STALE]
        );
    }

    /**
     * Mark all non-stale assets for a chapter as stale.
     *
     * @param int $chapterid
     */
    public static function mark_chapter_stale(int $chapterid): void {
        global $DB;
        $DB->set_field_select(
            'local_aireader_asset',
            'status',
            self::STATUS_STALE,
            'chapterid = :chapterid AND status <> :stale',
            ['chapterid' => $chapterid, 'stale' => self::STATUS_STALE]
        );
    }

    /**
     * Queue a regeneration task for every asset attached to a course module.
     *
     * Only the configured model's assets: another model's cannot be brought up
     * to date, and once that model is shut down asking would fail and mark a
     * recording that still plays as broken.
     *
     * @param int $cmid
     */
    public static function queue_regeneration_for_cm(int $cmid): void {
        global $DB;
        $model = self::configured_model();
        $rows = $DB->get_records('local_aireader_asset', ['cmid' => $cmid, 'model' => $model], '', 'id');
        foreach ($rows as $row) {
            self::queue_generation((int)$row->id);
        }
    }

    /**
     * For every enabled non-default language, ensure a pending asset row exists
     * for the given cm (or for each visible chapter of a book) and queue
     * generation. Only meaningful when `eager_languages_on_save` is on.
     *
     * @param int $cmid Course module id.
     */
    public static function queue_eager_language_generation_for_cm(int $cmid): void {
        global $DB, $CFG;
        $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id,course,instance,module');
        if (!$cm) {
            return;
        }
        $modnamerec = $DB->get_record('modules', ['id' => $cm->module], 'name');
        if (!$modnamerec) {
            return;
        }
        $modname = (string)$modnamerec->name;
        if (!in_array($modname, ['page', 'book'], true)) {
            return;
        }

        $enabled = self::enabled_languages();
        if (count($enabled) <= 1) {
            return;
        }
        $sourcelang = (string)($CFG->lang ?? 'en');
        $voice = (string)(get_config('local_aireader', 'voice') ?: 'marin');
        $model = self::configured_model();
        $context = \context_module::instance($cmid);

        // Determine the set of (cmid, chapterid) tuples to seed.
        $tuples = [];
        if ($modname === 'page') {
            $tuples[] = [$cmid, 0];
        } else {
            $chapters = $DB->get_records('book_chapters', ['bookid' => $cm->instance, 'hidden' => 0], 'pagenum ASC', 'id');
            foreach ($chapters as $ch) {
                $tuples[] = [$cmid, (int)$ch->id];
            }
        }

        $maxchars = self::max_narration_chars();
        foreach ($tuples as [$thiscmid, $chapterid]) {
            try {
                $extracted = \local_aireader\manager\content_extractor::extract(
                    $modname,
                    $thiscmid,
                    $chapterid > 0 ? $chapterid : null
                );
            } catch (\Throwable $e) {
                continue;
            }
            // Skip eager pre-generation for over-cap content; the per-asset
            // task will surface a clean error on the source-language asset.
            if ($maxchars > 0 && mb_strlen($extracted['text']) > $maxchars) {
                continue;
            }
            foreach ($enabled as $lang) {
                if (\local_aireader\manager\translation_manager::is_same_language($sourcelang, $lang)) {
                    // Source-language row is already handled by queue_regeneration_for_cm.
                    continue;
                }
                $hash = self::compute_hash(
                    $modname,
                    $thiscmid,
                    $chapterid > 0 ? $chapterid : null,
                    $lang,
                    $voice,
                    $model,
                    $extracted['text']
                );
                [$asset, $matched] = self::ensure_row([
                    'courseid'   => (int)$cm->course,
                    'cmid'       => $thiscmid,
                    'contextid'  => (int)$context->id,
                    'module'     => $modname,
                    'instanceid' => (int)$cm->instance,
                    'chapterid'  => $chapterid,
                    'lang'       => $lang,
                    'voice'      => $voice,
                    'model'      => $model,
                    'sourcehash' => $hash,
                ]);
                if (!$matched || $asset->status !== self::STATUS_READY) {
                    self::queue_generation((int)$asset->id);
                }
            }
        }
    }

    /**
     * Return the trimmed, deduplicated list of enabled languages from settings.
     *
     * Merges the checklist setting (`enabled_languages`, stored as a
     * comma-separated code list) with the free-text escape hatch
     * (`enabled_languages_extra`) that lets admins enable languages OpenAI
     * ships before the plugin's built-in checklist catches up. Codes are
     * normalised to Moodle's lowercase/underscore form so hand-typed variants
     * like "PT-BR" match the codes the player and translator use.
     *
     * @return string[]
     */
    public static function enabled_languages(): array {
        $raw = (string)(get_config('local_aireader', 'enabled_languages') ?: 'en');
        $extra = (string)get_config('local_aireader', 'enabled_languages_extra');
        $codes = preg_split('/[\s,;]+/', $raw . ',' . $extra, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $clean = [];
        foreach ($codes as $c) {
            $c = strtolower(str_replace('-', '_', trim($c)));
            if ($c !== '' && !in_array($c, $clean, true)) {
                $clean[] = $c;
            }
        }
        return $clean ?: ['en'];
    }

    /**
     * The language the player starts in when nothing about the learner says
     * otherwise.
     *
     * Resolution order, first hit wins, and only offered languages count:
     *
     * 1. The `default_language` setting, when set to an offered language.
     * 2. The site language (`$CFG->lang`), exactly, then its base code, so a
     *    site on `en_us` still lands on `en`.
     * 3. The first offered language.
     *
     * Step 3 is the pre-1.8.3 behaviour and the reason this exists: the
     * offered-languages checklist is alphabetical by name, so an English site
     * that added Afrikaans and Arabic started every player in Afrikaans.
     *
     * @return string Moodle language code.
     */
    public static function default_language(): string {
        global $CFG;
        $enabled = self::enabled_languages();

        $configured = self::normalise_language_code((string)get_config('local_aireader', 'default_language'));
        if ($configured !== '' && in_array($configured, $enabled, true)) {
            return $configured;
        }

        $match = self::match_offered_language((string)($CFG->lang ?? 'en'), $enabled);
        return $match ?? $enabled[0];
    }

    /**
     * The language the player should start in for a particular learner.
     *
     * A learner whose Moodle interface language is one of the offered
     * languages gets that, on the same principle as the rest of their UI;
     * everyone else gets {@see default_language()}.
     *
     * @param string $learnerlang The learner's interface language, i.e. current_language().
     * @return string Moodle language code.
     */
    public static function resolve_language(string $learnerlang): string {
        return self::match_offered_language($learnerlang, self::enabled_languages()) ?? self::default_language();
    }

    /**
     * Find an offered language matching a code, exactly or by base code.
     *
     * `en_us` matches an offered `en`; `pt` does not match an offered `pt_br`,
     * since a learner asking for Portuguese has not asked for Brazilian.
     *
     * @param string $code Language code to match.
     * @param string[] $enabled Offered language codes, normalised.
     * @return string|null The offered code, or null when nothing matches.
     */
    private static function match_offered_language(string $code, array $enabled): ?string {
        $code = self::normalise_language_code($code);
        if ($code === '') {
            return null;
        }
        if (in_array($code, $enabled, true)) {
            return $code;
        }
        $base = preg_replace('/_.*$/', '', $code);
        if ($base !== $code && in_array($base, $enabled, true)) {
            return $base;
        }
        return null;
    }

    /**
     * Normalise a language code to the lowercase/underscore form used throughout.
     *
     * @param string $code Raw code, e.g. 'PT-BR'.
     * @return string e.g. 'pt_br'; empty when the input was blank.
     */
    private static function normalise_language_code(string $code): string {
        return strtolower(str_replace('-', '_', trim($code)));
    }

    /**
     * The site's default TTS voice: used when the client requests none, and
     * always available to learners regardless of the enabled-voices checklist.
     *
     * @return string Lowercased voice id.
     */
    public static function default_voice(): string {
        return strtolower(trim((string)(get_config('local_aireader', 'voice') ?: 'marin')));
    }

    /**
     * Return the deduplicated list of voices learners may request.
     *
     * Mirrors {@see enabled_languages()}: merges the checklist setting
     * (`enabled_voices`, stored as a comma-separated id list) with the
     * free-text escape hatch (`enabled_voices_extra`) for voices OpenAI ships
     * before the plugin's built-in checklist catches up. The default voice is
     * always first, it is the initial selection and stays available even
     * when unticked.
     *
     * @return string[] Voice ids, default voice first.
     */
    public static function enabled_voices(): array {
        $raw = (string)get_config('local_aireader', 'enabled_voices');
        $extra = (string)get_config('local_aireader', 'enabled_voices_extra');
        $codes = preg_split('/[\s,;]+/', $raw . ',' . $extra, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $clean = [self::default_voice()];
        foreach ($codes as $c) {
            $c = strtolower(trim($c));
            if ($c !== '' && !in_array($c, $clean, true)) {
                $clean[] = $c;
            }
        }
        return $clean;
    }

    /**
     * Purge all assets attached to a course module.
     *
     * @param int $cmid
     */
    public static function purge_cm(int $cmid): void {
        global $DB;
        self::purge_assets($DB->get_records('local_aireader_asset', ['cmid' => $cmid]));
    }

    /**
     * Purge all assets attached to a chapter.
     *
     * @param int $chapterid
     */
    public static function purge_chapter(int $chapterid): void {
        global $DB;
        self::purge_assets($DB->get_records('local_aireader_asset', ['chapterid' => $chapterid]));
    }

    /**
     * Delete a single asset row and its stored file.
     *
     * @param \stdClass $asset
     */
    public static function purge_asset(\stdClass $asset): void {
        self::purge_assets([$asset]);
    }

    /**
     * Recover cleanup skipped when source deletion overlapped an active worker.
     *
     * This sweep also runs in local-storage mode: a source-deletion event is
     * not repeated when a generation or transfer lock later becomes available.
     *
     * @param int $limit Maximum orphan assets to consider in this run.
     * @return int Number of assets removed, excluding busy workers.
     */
    public static function purge_orphaned(int $limit = 25): int {
        global $DB;
        if ($limit < 1) {
            return 0;
        }
        $assets = $DB->get_records_sql("SELECT a.*
                                        FROM {local_aireader_asset} a
                                   LEFT JOIN {course_modules} cm ON cm.id = a.cmid
                                   LEFT JOIN {book_chapters} bc ON bc.id = a.chapterid
                                       WHERE cm.id IS NULL
                                          OR (a.module = :book AND a.chapterid > 0 AND bc.id IS NULL)
                                    ORDER BY a.id", ['book' => 'book'], 0, $limit);
        return self::purge_assets($assets);
    }

    /**
     * Delete a batch of asset rows, their stored files, and dependent data.
     *
     * Stored files must be deleted per (context, itemid) through the File API,
     * and serialized with generation/offloading. Each asset and its dependent
     * data are removed atomically; remote deletion work survives until S3 confirms removal.
     * Busy workers are skipped and recovered by the orphan or stale-asset sweep.
     *
     * @param \stdClass[] $assets Asset rows (id and contextid required).
     * @param int|null $stalecutoff Recheck stale status and age under the lock when set.
     * @return int Number of assets removed.
     */
    private static function purge_assets(array $assets, ?int $stalecutoff = null): int {
        global $DB;
        if (!$assets) {
            return 0;
        }
        $fs = get_file_storage();
        $purged = 0;
        foreach ($assets as $asset) {
            $lock = s3_storage::lock((int)$asset->id);
            if (!$lock) {
                continue;
            }
            try {
                // A worker may have regenerated this row after the sweep selected
                // it. Its current status and age, not the old snapshot, govern
                // retention once we have exclusive access to its stored audio.
                $asset = $DB->get_record('local_aireader_asset', ['id' => $asset->id]);
                if (!$asset) {
                    continue;
                }
                if (
                    $stalecutoff !== null
                    && ($asset->status !== self::STATUS_STALE || (int)$asset->timemodified >= $stalecutoff)
                ) {
                    continue;
                }
                $transaction = $DB->start_delegated_transaction();
                try {
                    s3_storage::retire((int)$asset->id);
                    $fs->delete_area_files($asset->contextid, 'local_aireader', 'audio', $asset->id);
                    $DB->delete_records('local_aireader_position', ['assetid' => $asset->id]);
                    $DB->delete_records('local_aireader_listen', ['assetid' => $asset->id]);
                    $DB->delete_records('local_aireader_segment', ['assetid' => $asset->id]);
                    $DB->delete_records('local_aireader_asset', ['id' => $asset->id]);
                    $transaction->allow_commit();
                } catch (\Throwable $e) {
                    $transaction->rollback($e);
                }
                $purged++;
            } finally {
                $lock->release();
            }
        }
        return $purged;
    }

    /**
     * Purge stale asset rows (and their stored mp3s) older than the given age.
     *
     * Stale rows are produced when source content changes and a fresh asset row
     * is created in its place. They sit around so the audit trail is preserved
     * and so an in-flight regeneration task doesn't suddenly find its row gone,
     * but they are otherwise unreferenced and safe to remove once cold.
     *
     * @param int $olderthanseconds Maximum age in seconds (rows with timemodified
     *                               more than this many seconds in the past are
     *                               eligible for deletion).
     * @param int $batchlimit Soft cap on how many rows to delete in one run, to
     *                       avoid long-running cron jobs on backlogged sites.
     *                       0 means "no cap".
     * @return int Number of asset rows purged.
     */
    public static function purge_stale_older_than(int $olderthanseconds, int $batchlimit = 500): int {
        global $DB;
        if ($olderthanseconds <= 0) {
            return 0;
        }
        $cutoff = time() - $olderthanseconds;
        $rows = $DB->get_records_select(
            'local_aireader_asset',
            'status = :status AND timemodified < :cutoff',
            ['status' => self::STATUS_STALE, 'cutoff' => $cutoff],
            'timemodified ASC',
            '*',
            0,
            $batchlimit > 0 ? $batchlimit : 0
        );
        return self::purge_assets($rows, $cutoff);
    }
}
