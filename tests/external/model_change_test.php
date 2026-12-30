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
 * Tests for changing the TTS model on a site that already has audio.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aireader\external;

use local_aireader\manager\asset_manager;
use local_aireader\manager\content_extractor;
use local_aireader\manager\storage;
use local_aireader\task\generate_audio;

/**
 * A recording outlives the model that made it.
 *
 * @coversDefaultClass \local_aireader\external\get_status
 */
final class model_change_test extends \advanced_testcase {
    /** @var \stdClass Course module of the page under test. */
    private $cm;

    /**
     * A page with one finished recording from the old model, on a site now set to the new one.
     *
     * @return int The recording's asset id.
     */
    private function site_after_switch(): int {
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['enabled' => 1, 'enable_page' => 1, 'enabled_languages' => 'en', 'voice' => 'marin'] as $name => $value) {
            set_config($name, $value, 'local_aireader');
        }
        set_config('enabled_voices', 'marin', 'local_aireader');
        set_config('model', 'chirp3-hd', 'local_aireader');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'content' => '<p>Original text.</p>']);
        $this->cm = get_coursemodule_from_instance('page', $page->id, $course->id, false, MUST_EXIST);
        return $this->recording('gpt-4o-mini-tts');
    }

    /**
     * Store a finished recording of the page's current text.
     *
     * @param string $model
     * @return int Asset id.
     */
    private function recording(string $model): int {
        $context = \context_module::instance((int)$this->cm->id);
        $text = content_extractor::extract('page', (int)$this->cm->id, null)['text'];
        [$asset] = asset_manager::ensure_row([
            'courseid' => (int)$this->cm->course, 'cmid' => (int)$this->cm->id, 'contextid' => (int)$context->id,
            'module' => 'page', 'instanceid' => (int)$this->cm->instance, 'chapterid' => 0, 'lang' => 'en',
            'voice' => 'marin', 'model' => $model,
            'sourcehash' => asset_manager::compute_hash('page', (int)$this->cm->id, null, 'en', 'marin', $model, $text),
        ]);
        $file = storage::store_mp3((int)$asset->id, (int)$context->id, 'mp3');
        asset_manager::record_generated((int)$asset->id, (int)$file->get_id(), 3, null, 10);
        return (int)$asset->id;
    }

    /**
     * Open the page as the player does.
     *
     * @return array
     */
    private function view(): array {
        return get_status::execute((int)$this->cm->id, 'page');
    }

    /**
     * How many recordings are waiting to be made.
     *
     * @return int
     */
    private function queued(): int {
        return count(\core\task\manager::get_adhoc_tasks(generate_audio::class));
    }

    /**
     * Opening a page after the switch plays the old recording and buys nothing.
     *
     * @covers ::execute
     */
    public function test_existing_audio_is_kept(): void {
        global $DB;
        $id = $this->site_after_switch();
        $result = $this->view();
        $this->assertSame('ready', $result['status']);
        $this->assertSame($id, $result['assetid']);
        $this->assertNotEmpty($result['audiourl']);
        $this->assertSame(0, $this->queued());
        $this->assertSame(1, $DB->count_records('local_aireader_asset'));
    }

    /**
     * Saving the page without changing its text does not throw the recording away.
     *
     * @covers ::execute
     */
    public function test_saving_without_a_text_change_keeps_the_audio(): void {
        $id = $this->site_after_switch();
        asset_manager::mark_cm_stale((int)$this->cm->id);
        asset_manager::queue_regeneration_for_cm((int)$this->cm->id);
        $this->assertSame(0, $this->queued());
        $this->assertSame($id, $this->view()['assetid']);
        $this->assertSame(asset_manager::STATUS_READY, asset_manager::get_by_id($id)->status);
    }

    /**
     * New text needs a new recording, from the new model.
     *
     * @covers ::execute
     */
    public function test_changed_text_is_recorded_with_the_new_model(): void {
        global $DB;
        $id = $this->site_after_switch();
        $DB->set_field('page', 'content', '<p>Different text.</p>', ['id' => $this->cm->instance]);
        $result = $this->view();
        $this->assertNotSame($id, $result['assetid']);
        $this->assertSame('pending', $result['status']);
        $this->assertSame('chirp3-hd', asset_manager::get_by_id($result['assetid'])->model);
        $this->assertSame(1, $this->queued());
    }

    /**
     * A row whose audio file is gone is not offered.
     *
     * @covers ::execute
     */
    public function test_missing_audio_is_not_reused(): void {
        $id = $this->site_after_switch();
        get_file_storage()->delete_area_files(\context_module::instance((int)$this->cm->id)->id, storage::COMPONENT);
        $this->assertNotSame($id, $this->view()['assetid']);
        $this->assertSame(1, $this->queued());
    }

    /**
     * Regenerate replaces a kept recording, and the old one is then retired.
     *
     * @covers \local_aireader\external\request_regen::execute
     * @covers \local_aireader\manager\asset_manager::retire_other_models
     */
    public function test_regenerate_moves_the_page_to_the_new_model(): void {
        $old = $this->site_after_switch();
        $this->assertTrue(request_regen::execute((int)$this->cm->id, 'page')['queued']);
        $this->assertSame(1, $this->queued());
        $this->assertSame('pending', $this->view()['status']);

        $new = $this->recording('chirp3-hd');
        asset_manager::retire_other_models(asset_manager::get_by_id($new));
        $this->assertSame($new, $this->view()['assetid']);
        $this->assertSame(asset_manager::STATUS_STALE, asset_manager::get_by_id($old)->status);
        $this->assertSame(asset_manager::STATUS_READY, asset_manager::get_by_id($new)->status);
    }

    /**
     * If the new model cannot make the page, learners still hear the old recording.
     *
     * @covers ::execute
     */
    public function test_a_failed_regeneration_falls_back_to_the_old_audio(): void {
        $old = $this->site_after_switch();
        request_regen::execute((int)$this->cm->id, 'page');
        $new = $this->view()['assetid'];
        asset_manager::update_status($new, asset_manager::STATUS_ERROR, 'no voice');
        $this->assertSame($old, $this->view()['assetid']);
    }

    /**
     * A language Google cannot speak fails before the translator is called.
     *
     * With no OpenAI key, reaching the translator would raise its own error instead.
     *
     * @covers \local_aireader\task\generate_audio::execute
     */
    public function test_unsupported_language_is_refused_before_translation(): void {
        global $DB;
        $this->site_after_switch();
        set_config('enabled_languages', 'en,af', 'local_aireader');
        $id = get_status::execute((int)$this->cm->id, 'page', 0, 'af')['assetid'];
        $task = new generate_audio();
        $task->set_custom_data(['assetid' => $id]);
        $task->set_attempts_available(12);
        ob_start();
        $task->execute();
        ob_end_clean();
        $asset = $DB->get_record('local_aireader_asset', ['id' => $id]);
        $this->assertSame(asset_manager::STATUS_ERROR, $asset->status);
        $this->assertStringContainsString('Chirp 3 HD', $asset->lasterror);
    }
}
