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
 * Upgrade steps for local_aireader.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade entry point.
 *
 * @param int $oldversion Previously-installed plugin version.
 * @return bool
 */
function xmldb_local_aireader_upgrade(int $oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026051400) {
        $table = new xmldb_table('local_aireader_override');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('chapterid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('unique_scope', XMLDB_INDEX_UNIQUE, ['cmid', 'chapterid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026051400, 'local', 'aireader');
    }

    if ($oldversion < 2026051401) {
        // No schema change; new scheduled task class shipped in db/tasks.php
        // and a stale_retention_days admin setting. core_plugin handles task
        // registration on upgrade.
        upgrade_plugin_savepoint(true, 2026051401, 'local', 'aireader');
    }

    if ($oldversion < 2026051402) {
        // Visual redesign of the player and offline placeholder; new styles.css.
        // No schema change.
        upgrade_plugin_savepoint(true, 2026051402, 'local', 'aireader');
    }

    if ($oldversion < 2026051500) {
        $table = new xmldb_table('local_aireader_translation');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('texthash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sourcelang', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, null);
        $table->add_field('targetlang', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, null);
        $table->add_field('model', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('translated', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('unique_translation', XMLDB_INDEX_UNIQUE, ['texthash', 'targetlang', 'model']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026051500, 'local', 'aireader');
    }

    if ($oldversion < 2026051501) {
        // No schema change; new admin settings for translation + enabled languages
        // need a version bump so admin_apply_default_settings() runs.
        upgrade_plugin_savepoint(true, 2026051501, 'local', 'aireader');
    }

    if ($oldversion < 2026051502) {
        // Language picker in the player UI + new CSS. No schema change; the
        // version bump is here so theme/js revs increment.
        upgrade_plugin_savepoint(true, 2026051502, 'local', 'aireader');
    }

    if ($oldversion < 2026051503) {
        // Add lastusedtime + index for LRU garbage-collection of unused translations.
        $table = new xmldb_table('local_aireader_translation');
        $field = new xmldb_field('lastusedtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            // Backfill existing rows so a brand-new value of 0 doesn't make them
            // immediately eligible for purge.
            $DB->execute('UPDATE {local_aireader_translation} SET lastusedtime = timemodified WHERE lastusedtime = 0');
        }
        $index = new xmldb_index('lastusedtime', XMLDB_INDEX_NOTUNIQUE, ['lastusedtime']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026051503, 'local', 'aireader');
    }

    if ($oldversion < 2026051600) {
        // Player UX: scrub bar, skip ±15s, playback speed, MediaSession,
        // keyboard shortcuts, "~N min listen" pre-play estimate. No schema
        // change; version bump so themerev/jsrev increments.
        upgrade_plugin_savepoint(true, 2026051600, 'local', 'aireader');
    }

    if ($oldversion < 2026051601) {
        $table = new xmldb_table('local_aireader_position');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('assetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('position', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('user_asset', XMLDB_INDEX_UNIQUE, ['userid', 'assetid']);
        $table->add_index('assetid', XMLDB_INDEX_NOTUNIQUE, ['assetid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026051601, 'local', 'aireader');
    }

    if ($oldversion < 2026051700) {
        $table = new xmldb_table('local_aireader_segment');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('assetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('idx', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('startms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('endms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('segtext', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('asset_idx', XMLDB_INDEX_UNIQUE, ['assetid', 'idx']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026051700, 'local', 'aireader');
    }

    if ($oldversion < 2026051701) {
        // Whisper alignment admin settings + get_transcript web service shipped;
        // bump so admin_apply_default_settings() registers the new defaults.
        upgrade_plugin_savepoint(true, 2026051701, 'local', 'aireader');
    }

    if ($oldversion < 2026051702) {
        // The align_audio adhoc task class shipped; no schema change.
        upgrade_plugin_savepoint(true, 2026051702, 'local', 'aireader');
    }

    if ($oldversion < 2026051703) {
        // Transcript pane + in-place <mark> highlighting + get_transcript wiring
        // in the AMD module; no schema change. Bump so jsrev/themerev increments.
        upgrade_plugin_savepoint(true, 2026051703, 'local', 'aireader');
    }

    if ($oldversion < 2026051704) {
        // Hotfix: tighten in-place wrap scope so navigation/breadcrumbs are
        // never touched. JS-only change; version bump so browsers fetch
        // the fixed AMD bundle.
        upgrade_plugin_savepoint(true, 2026051704, 'local', 'aireader');
    }

    if ($oldversion < 2026051705) {
        // Broaden in-place wrap container fallbacks (now safe because the
        // walker's WRAP_REJECT_SELECTOR strictly excludes chrome). Adds
        // console.info diagnostics so we can see why in-place falls back.
        upgrade_plugin_savepoint(true, 2026051705, 'local', 'aireader');
    }

    if ($oldversion < 2026051706) {
        // Keep partial in-place marks alongside the transcript pane: lower
        // the threshold to 50% and stop rolling back successful marks when
        // ratio falls below it. Active-segment highlight now ticks marks
        // regardless of whether in-place is the "primary" visual.
        upgrade_plugin_savepoint(true, 2026051706, 'local', 'aireader');
    }

    if ($oldversion < 2026051707) {
        // CSS only: <mark> spans are now invisible at rest, with subtle
        // hover tint and full highlight only when the audio is narrating
        // that segment. Version bump so themerev rolls and clients pull
        // the fresh styles.css.
        upgrade_plugin_savepoint(true, 2026051707, 'local', 'aireader');
    }

    if ($oldversion < 2026051708) {
        // Hotfix: drop #region-main / [role="main"] fallbacks from the
        // in-place wrap container picker and add Moodle activity-chrome
        // (activity-header, completion-info, activity-information, badges)
        // to WRAP_REJECT_SELECTOR. Without this, the walker descended into
        // completion widgets whose JS broke when their text was wrapped,
        // cascading into nav/menu/player disappearing. JS-only change;
        // version bump so browsers fetch the fixed AMD bundle.
        upgrade_plugin_savepoint(true, 2026051708, 'local', 'aireader');
    }

    if ($oldversion < 2026051900) {
        // Release 1.0.0 security hardening pass: chapter-visibility gates,
        // lang allowlist enforcement on the external API, course/cm-scoped
        // require_login in the pluginfile handler, per-asset content size
        // cap (max_narration_chars), HTTPS-only outbound calls with private
        // IP / loopback blocking, sanitized OpenAI error snippets, narrower
        // PARAM types on web service returns, and removal of the unused
        // local/aireader:purge capability. No schema change; the version
        // bump registers the new max_narration_chars admin default.
        upgrade_plugin_savepoint(true, 2026051900, 'local', 'aireader');
    }

    if ($oldversion < 2026052000) {
        // Normalise page/no-chapter asset rows from NULL to 0 so the unique
        // variant index prevents duplicate page assets across all supported DBs.
        $table = new xmldb_table('local_aireader_asset');
        $field = new xmldb_field('chapterid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'instanceid');

        if ($dbman->field_exists($table, 'chapterid')) {
            $rows = $DB->get_records_select(
                'local_aireader_asset',
                'chapterid IS NULL OR chapterid = :zero',
                ['zero' => 0],
                'cmid ASC, lang ASC, voice ASC, model ASC, sourcehash ASC, status ASC, timemodified DESC, id DESC'
            );
            $groups = [];
            foreach ($rows as $row) {
                $key = implode('|', [
                    (int)$row->cmid,
                    (string)$row->lang,
                    (string)$row->voice,
                    (string)$row->model,
                    (string)$row->sourcehash,
                ]);
                $groups[$key][] = $row;
            }

            $fs = get_file_storage();
            $priority = [
                'ready' => 5,
                'generating' => 4,
                'pending' => 3,
                'stale' => 2,
                'error' => 1,
            ];
            foreach ($groups as $group) {
                if (count($group) <= 1) {
                    continue;
                }
                usort($group, static function ($a, $b) use ($priority): int {
                    $ap = $priority[$a->status] ?? 0;
                    $bp = $priority[$b->status] ?? 0;
                    if ($ap !== $bp) {
                        return $bp <=> $ap;
                    }
                    if ((int)$a->timemodified !== (int)$b->timemodified) {
                        return (int)$b->timemodified <=> (int)$a->timemodified;
                    }
                    return (int)$b->id <=> (int)$a->id;
                });
                array_shift($group);
                foreach ($group as $duplicate) {
                    $fs->delete_area_files((int)$duplicate->contextid, 'local_aireader', 'audio', (int)$duplicate->id);
                    $DB->delete_records('local_aireader_position', ['assetid' => $duplicate->id]);
                    if ($dbman->table_exists(new xmldb_table('local_aireader_listen'))) {
                        $DB->delete_records('local_aireader_listen', ['assetid' => $duplicate->id]);
                    }
                    $DB->delete_records('local_aireader_segment', ['assetid' => $duplicate->id]);
                    $DB->delete_records('local_aireader_asset', ['id' => $duplicate->id]);
                }
            }

            $DB->execute('UPDATE {local_aireader_asset} SET chapterid = 0 WHERE chapterid IS NULL');

            // The chapterid column participates in two indexes; the DDL engine
            // refuses to tighten its NOT NULL constraint while either is in
            // place. Drop them, alter the column, then re-create the indexes.
            $variantindex = new xmldb_index(
                'unique_variant',
                XMLDB_INDEX_UNIQUE,
                ['cmid', 'chapterid', 'lang', 'voice', 'model', 'sourcehash']
            );
            if ($dbman->index_exists($table, $variantindex)) {
                $dbman->drop_index($table, $variantindex);
            }
            $cmchapterindex = new xmldb_index(
                'cmid_chapter',
                XMLDB_INDEX_NOTUNIQUE,
                ['cmid', 'chapterid']
            );
            if ($dbman->index_exists($table, $cmchapterindex)) {
                $dbman->drop_index($table, $cmchapterindex);
            }

            $dbman->change_field_notnull($table, $field);
            $dbman->change_field_default($table, $field);

            $dbman->add_index($table, $variantindex);
            $dbman->add_index($table, $cmchapterindex);
        }

        upgrade_plugin_savepoint(true, 2026052000, 'local', 'aireader');
    }

    if ($oldversion < 2026053000) {
        // Add inputchars to the asset table: the narration character count
        // captured at generation, used as the basis for per-asset cost
        // estimation on the new audio log report. Nullable, so historical rows
        // (generated before this release) simply report an unknown cost.
        $table = new xmldb_table('local_aireader_asset');
        $field = new xmldb_field('inputchars', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'durationsecs');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026053000, 'local', 'aireader');
    }

    if ($oldversion < 2026053001) {
        // No schema change: adds the admin-editable, date-effective pricing
        // setting and the cost-by-course report. The version bump registers the
        // new "pricing" admin default via admin_apply_default_settings().
        upgrade_plugin_savepoint(true, 2026053001, 'local', 'aireader');
    }

    if ($oldversion < 2026053002) {
        // JS-only karaoke accuracy fixes (forward search cursor, suffix
        // fallback, per-text-node wrapping across element boundaries). The
        // version bump rolls jsrev so browsers fetch the rebuilt AMD bundle.
        upgrade_plugin_savepoint(true, 2026053002, 'local', 'aireader');
    }

    if ($oldversion < 2026060200) {
        // Release 1.3.0 (in progress): per-activity audio download button. New
        // allow_downloads admin default + a rebuilt AMD bundle; the version
        // bump registers the default and rolls jsrev so browsers fetch the
        // bundle carrying the download control. No schema change.
        upgrade_plugin_savepoint(true, 2026060200, 'local', 'aireader');
    }

    if ($oldversion < 2026060400) {
        // Activity completion by listening progress. Adds site-gated, per-CM
        // completion settings and per-user listened ranges separate from the
        // resume-position table so seeking cannot satisfy the rule by itself.
        $listentable = new xmldb_table('local_aireader_listen');
        $listentable->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $listentable->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $listentable->add_field('assetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $listentable->add_field('startms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $listentable->add_field('endms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $listentable->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $listentable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $listentable->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $listentable->add_index('user_asset_start', XMLDB_INDEX_NOTUNIQUE, ['userid', 'assetid', 'startms']);
        $listentable->add_index('assetid', XMLDB_INDEX_NOTUNIQUE, ['assetid']);
        if (!$dbman->table_exists($listentable)) {
            $dbman->create_table($listentable);
        }

        $completiontable = new xmldb_table('local_aireader_completion');
        $completiontable->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $completiontable->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $completiontable->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $completiontable->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $completiontable->add_field('threshold', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '80');
        $completiontable->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $completiontable->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $completiontable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $completiontable->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $completiontable->add_index('unique_cmid', XMLDB_INDEX_UNIQUE, ['cmid']);
        if (!$dbman->table_exists($completiontable)) {
            $dbman->create_table($completiontable);
        }

        upgrade_plugin_savepoint(true, 2026060400, 'local', 'aireader');
    }

    if ($oldversion < 2026070802) {
        // Course-level "Download all narration" page. No schema change; the
        // version bump registers the new download_warn_threshold_mb admin
        // default via admin_apply_default_settings().
        upgrade_plugin_savepoint(true, 2026070802, 'local', 'aireader');
    }

    if ($oldversion < 2026070803) {
        // Admin usage dashboard (Site admin → Reports → AI Reader usage
        // dashboard). Aggregate-only reporting over existing data; no schema
        // change and no new personal data.
        upgrade_plugin_savepoint(true, 2026070803, 'local', 'aireader');
    }

    if ($oldversion < 2026070804) {
        // Defer in-place karaoke highlighting until the learner engages the
        // reader (JS-only change). Version bump rolls jsrev so browsers fetch
        // the rebuilt AMD bundle. No schema change.
        upgrade_plugin_savepoint(true, 2026070804, 'local', 'aireader');
    }

    if ($oldversion < 2026070805) {
        // Admin toggle for whether in-page highlights are click-to-seek. No
        // schema change; the version bump registers the new
        // highlight_interactive admin default and rolls jsrev/themerev.
        upgrade_plugin_savepoint(true, 2026070805, 'local', 'aireader');
    }

    if ($oldversion < 2026072211) {
        // New translation defaults: gpt-5-mini and a stricter system prompt.
        // Saving the settings page persists the visible defaults into config,
        // so sites that never customised these hold the old default text:
        // migrate exactly those; any admin-customised value is left alone.
        $oldmodel = 'gpt-4o-mini';
        if (trim((string)get_config('local_aireader', 'translation_model')) === $oldmodel) {
            set_config('translation_model', 'gpt-5-mini', 'local_aireader');
        }

        $oldprompt = 'You are an academic translator. Translate the following text from {source} to {target}. '
            . 'Preserve all proper nouns, technical terminology, code identifiers, mathematical notation, '
            . 'and chemical or biological names exactly as written. Maintain paragraph breaks and sentence '
            . 'structure. Do not add commentary, headings, or explanations — output only the translation.';
        if (trim((string)get_config('local_aireader', 'translation_prompt')) === $oldprompt) {
            set_config(
                'translation_prompt',
                get_string('default_translation_prompt', 'local_aireader'),
                'local_aireader'
            );
        }

        upgrade_plugin_savepoint(true, 2026072211, 'local', 'aireader');
    }

    if ($oldversion < 2026072212) {
        // Learner voice picker. No schema change (assets were always keyed by
        // voice); the version bump registers the enabled_voices /
        // enabled_voices_extra admin defaults and rolls jsrev/themerev for the
        // updated player bundle and styles.
        upgrade_plugin_savepoint(true, 2026072212, 'local', 'aireader');
    }

    if ($oldversion < 2026072220) {
        // Redesigned admin settings page (section cards, sidebar, advanced
        // collapse). Purely presentational, no schema or config change; the
        // version bump rolls jsrev/themerev for the new admin_settings AMD
        // module and stylesheet, and registers the new hook callback.
        upgrade_plugin_savepoint(true, 2026072220, 'local', 'aireader');
    }

    if ($oldversion < 2026072230) {
        // Three compact player designs (slimbar / slimpill / dockpill) built
        // on the new player_slim template. No schema change; existing
        // player_design values keep working, the version bump rolls
        // jsrev/themerev for the updated player bundle, template, and styles.
        upgrade_plugin_savepoint(true, 2026072230, 'local', 'aireader');
    }

    if ($oldversion < 2026091400) {
        // Per-asset retry cool-down. Dropping the task row as soon as a failure
        // is judged permanent is what unblocks re-queueing, but it also removes
        // the only thing that was throttling it: get_status re-queues any
        // pending/stale/error asset on every call. These four fields let the
        // asset carry its own backoff so a deterministic failure costs about
        // one run a day instead of one per cron cycle.
        $table = new xmldb_table('local_aireader_asset');

        $fields = [
            new xmldb_field('failcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'lasterror'),
            new xmldb_field('retryafter', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'failcount'),
            new xmldb_field('alignfailcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'retryafter'),
            new xmldb_field('alignretryafter', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'alignfailcount'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026091400, 'local', 'aireader');
    }

    if ($oldversion < 2026100200) {
        // Single-language course downloads and the docked player's mobile
        // language picker. No schema change; the bump rolls themerev for the
        // updated stylesheet.
        upgrade_plugin_savepoint(true, 2026100200, 'local', 'aireader');
    }

    if ($oldversion < 2026100300) {
        $table = new xmldb_table('local_aireader_asset');
        $fields = [
            new xmldb_field('s3objectid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'fileid'),
            new xmldb_field('s3retryafter', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 's3objectid'),
            new xmldb_field('s3lasterror', XMLDB_TYPE_TEXT, null, null, null, null, null, 's3retryafter'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Keep destinations after an asset is deleted so remote cleanup can retry safely.
        $table = new xmldb_table('local_aireader_s3');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('assetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('bucket', XMLDB_TYPE_CHAR, '63', null, XMLDB_NOTNULL);
        $table->add_field('region', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
        $table->add_field('objectkey', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('filesize', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'pending');
        $table->add_field('failcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('retryafter', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('lasterror', XMLDB_TYPE_TEXT);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('destination', XMLDB_INDEX_UNIQUE, ['bucket', 'objectkey']);
        $table->add_index('assetid', XMLDB_INDEX_NOTUNIQUE, ['assetid']);
        $table->add_index('status_retryafter', XMLDB_INDEX_NOTUNIQUE, ['status', 'retryafter']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026100300, 'local', 'aireader');
    }

    if ($oldversion < 2026100301) {
        // OpenAI shuts gpt-5-mini (gpt-5-mini-2025-08-07) down on 2026-12-11
        // and names gpt-5.6-terra as its replacement. Sites that saved the
        // settings page hold the old default in config; move exactly those,
        // leaving any other admin-chosen model alone.
        $current = trim((string)get_config('local_aireader', 'translation_model'));
        if (in_array($current, ['gpt-5-mini', 'gpt-5-mini-2025-08-07'], true)) {
            set_config('translation_model', 'gpt-5.6-terra', 'local_aireader');
        }
        upgrade_plugin_savepoint(true, 2026100301, 'local', 'aireader');
    }

    if ($oldversion < 2026123000) {
        // The saved price list has no line for the new Google voices, which
        // would leave their cost blank. Add one; the model itself is left alone,
        // because switching needs a Google API key only an admin can supply.
        $pricing = (string)get_config('local_aireader', 'pricing');
        if (trim($pricing) !== '' && !preg_match('/^\s*chirp3-hd\s*,/mi', $pricing)) {
            set_config('pricing', rtrim($pricing) . "\nchirp3-hd, 30.00", 'local_aireader');
        }
        upgrade_plugin_savepoint(true, 2026123000, 'local', 'aireader');
    }

    return true;
}
