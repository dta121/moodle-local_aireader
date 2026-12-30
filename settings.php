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
 * Admin settings for local_aireader.
 *
 * The page is organised into sections matching the redesigned settings UI
 * (see amd/src/admin_settings.js, which turns the rendered form into section
 * cards with a sidebar): Setup & connection, Content & generation, Storage, Player,
 * Cost tracking, Languages & translation, Transcript & highlighting. Settings
 * listed in hook_callbacks::ADMIN_ADVANCED_SETTINGS render inside each
 * section's collapsed "advanced" area, so keep that list in sync when adding
 * settings here.
 *
 * @package    local_aireader
 * @copyright  2026 Saylor Academy
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Audio generation log report. Registered outside the $hassiteconfig block and
// guarded by its own capability so managers can view it without full site
// configuration access.
$ADMIN->add('reports', new admin_externalpage(
    'local_aireader_dashboard',
    get_string('report_dashboard_pluginname', 'local_aireader'),
    new moodle_url('/local/aireader/dashboard.php'),
    'local/aireader:viewlog'
));

$ADMIN->add('reports', new admin_externalpage(
    'local_aireader_log',
    get_string('report_pluginname', 'local_aireader'),
    new moodle_url('/local/aireader/report.php'),
    'local/aireader:viewlog'
));

$ADMIN->add('reports', new admin_externalpage(
    'local_aireader_costs',
    get_string('report_costbycourse_pluginname', 'local_aireader'),
    new moodle_url('/local/aireader/costs.php'),
    'local/aireader:viewlog'
));

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_aireader', get_string('pluginname', 'local_aireader'));
    $ADMIN->add('localplugins', $settings);

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aireader_storage',
        get_string('s3_page_title', 'local_aireader'),
        new moodle_url('/local/aireader/s3storage.php'),
        'moodle/site:config'
    ));

    // Section: Setup & connection.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_setup',
        get_string('setting_heading_setup', 'local_aireader'),
        get_string('setting_heading_setup_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/enabled',
        get_string('setting_enabled', 'local_aireader'),
        get_string('setting_enabled_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_aireader/openai_api_key',
        get_string('setting_apikey', 'local_aireader'),
        get_string('setting_apikey_desc', 'local_aireader'),
        ''
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_aireader/google_api_key',
        get_string('setting_googleapikey', 'local_aireader'),
        get_string('setting_googleapikey_desc', 'local_aireader'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/model',
        get_string('setting_model', 'local_aireader'),
        get_string('setting_model_desc', 'local_aireader'),
        \local_aireader\manager\google_client::MODEL,
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/voice',
        get_string('setting_voice', 'local_aireader'),
        get_string('setting_voice_desc', 'local_aireader'),
        'marin',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_configmulticheckbox(
        'local_aireader/enabled_voices',
        get_string('setting_enabledvoices', 'local_aireader'),
        get_string('setting_enabledvoices_desc', 'local_aireader'),
        ['marin' => 1],
        \local_aireader\manager\openai_client::supported_voices()
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/enabled_voices_extra',
        get_string('setting_enabledvoicesextra', 'local_aireader'),
        get_string('setting_enabledvoicesextra_desc', 'local_aireader'),
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/openai_endpoint',
        get_string('setting_endpoint', 'local_aireader'),
        get_string('setting_endpoint_desc', 'local_aireader'),
        'https://api.openai.com/v1/audio/speech',
        PARAM_URL
    ));

    // Section: Content & generation.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_content',
        get_string('setting_heading_content', 'local_aireader'),
        get_string('setting_heading_content_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/enable_page',
        get_string('setting_enable_page', 'local_aireader'),
        get_string('setting_enable_page_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/enable_book',
        get_string('setting_enable_book', 'local_aireader'),
        get_string('setting_enable_book_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/auto_generate_on_save',
        get_string('setting_autogen', 'local_aireader'),
        get_string('setting_autogen_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_aireader/narration_prompt',
        get_string('setting_prompt', 'local_aireader'),
        get_string('setting_prompt_desc', 'local_aireader'),
        get_string('default_prompt', 'local_aireader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/chunk_size',
        get_string('setting_chunksize', 'local_aireader'),
        get_string('setting_chunksize_desc', 'local_aireader'),
        3800,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/poll_interval',
        get_string('setting_pollinterval', 'local_aireader'),
        get_string('setting_pollinterval_desc', 'local_aireader'),
        5,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/stale_retention_days',
        get_string('setting_staleretention', 'local_aireader'),
        get_string('setting_staleretention_desc', 'local_aireader'),
        14,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/max_narration_chars',
        get_string('setting_maxnarrationchars', 'local_aireader'),
        get_string('setting_maxnarrationchars_desc', 'local_aireader'),
        50000,
        PARAM_INT
    ));

    // Section: Storage.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_storage',
        get_string('setting_heading_storage', 'local_aireader'),
        get_string(
            'setting_heading_storage_desc',
            'local_aireader',
            (new moodle_url('/local/aireader/s3storage.php'))->out(false)
        )
    ));

    $settings->add(new admin_setting_configselect(
        'local_aireader/storage_mode',
        get_string('setting_storagemode', 'local_aireader'),
        get_string('setting_storagemode_desc', 'local_aireader'),
        'local',
        [
            'local' => get_string('storage_mode_local', 'local_aireader'),
            'mirror' => get_string('storage_mode_mirror', 'local_aireader'),
            'primary' => get_string('storage_mode_primary', 'local_aireader'),
        ]
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/s3_bucket',
        get_string('setting_s3bucket', 'local_aireader'),
        get_string('setting_s3bucket_desc', 'local_aireader'),
        '',
        '/\A(?:(?![0-9]+(?:\.[0-9]+){3}\z)(?!.*\.\.)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9])?\z/'
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/s3_region',
        get_string('setting_s3region', 'local_aireader'),
        get_string('setting_s3region_desc', 'local_aireader'),
        'us-east-1',
        '/\A[a-z]{2}(?:-[a-z]+)+-\d+\z/'
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/s3_prefix',
        get_string('setting_s3prefix', 'local_aireader'),
        get_string('setting_s3prefix_desc', 'local_aireader'),
        'moodle-aireader',
        '/\A[a-z0-9\/_-]{0,100}\z/'
    ));

    // Section: Player.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_player',
        get_string('setting_heading_player', 'local_aireader'),
        get_string('setting_heading_player_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configselect(
        'local_aireader/player_design',
        get_string('setting_playerdesign', 'local_aireader'),
        get_string('setting_playerdesign_desc', 'local_aireader'),
        'full',
        [
            'full'      => get_string('design_full', 'local_aireader'),
            'slimbar'   => get_string('design_slimbar', 'local_aireader'),
            'slimpill'  => get_string('design_slimpill', 'local_aireader'),
            'dockpill'  => get_string('design_dockpill', 'local_aireader'),
            'banner'    => get_string('design_banner', 'local_aireader'),
            'pill'      => get_string('design_pill', 'local_aireader'),
            'accordion' => get_string('design_accordion', 'local_aireader'),
            'inline'    => get_string('design_inline', 'local_aireader'),
        ]
    ));

    $settings->add(new admin_setting_configcolourpicker(
        'local_aireader/player_accent_color',
        get_string('setting_accentcolor', 'local_aireader'),
        get_string('setting_accentcolor_desc', 'local_aireader'),
        '#f86a01'
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/autoplay_on_expand',
        get_string('setting_autoplayonexpand', 'local_aireader'),
        get_string('setting_autoplayonexpand_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/allow_downloads',
        get_string('setting_allowdownloads', 'local_aireader'),
        get_string('setting_allowdownloads_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/enable_completion',
        get_string('setting_enablecompletion', 'local_aireader'),
        get_string('setting_enablecompletion_desc', 'local_aireader'),
        0
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_aireader/disclosure',
        get_string('setting_disclosure', 'local_aireader'),
        get_string('setting_disclosure_desc', 'local_aireader'),
        get_string('default_disclosure', 'local_aireader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/download_warn_threshold_mb',
        get_string('setting_downloadwarnthreshold', 'local_aireader'),
        get_string('setting_downloadwarnthreshold_desc', 'local_aireader'),
        100,
        PARAM_INT
    ));

    // Section: Cost tracking.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_cost',
        get_string('setting_heading_cost', 'local_aireader'),
        get_string('setting_heading_cost_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_aireader/pricing',
        get_string('setting_pricing', 'local_aireader'),
        get_string('setting_pricing_desc', 'local_aireader'),
        \local_aireader\manager\cost_calculator::default_pricing(),
        PARAM_RAW
    ));

    // Section: Languages & translation.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_languages',
        get_string('setting_heading_languages', 'local_aireader'),
        get_string('setting_heading_languages_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configmulticheckbox(
        'local_aireader/enabled_languages',
        get_string('setting_enabledlanguages', 'local_aireader'),
        get_string('setting_enabledlanguages_desc', 'local_aireader', $CFG->lang ?? 'en'),
        ['en' => 1],
        \local_aireader\manager\openai_translator::supported_languages()
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/enabled_languages_extra',
        get_string('setting_enabledlanguagesextra', 'local_aireader'),
        get_string('setting_enabledlanguagesextra_desc', 'local_aireader'),
        '',
        PARAM_TEXT
    ));

    // Every supported language is selectable, plus any extra codes already
    // enabled above, so a language added through the escape hatch can be the
    // default too. A choice that is not currently offered is ignored at run
    // time rather than rejected here, so unticking a language never leaves the
    // settings page unsaveable.
    $defaultlanguageoptions = ['' => get_string('setting_defaultlanguage_auto', 'local_aireader')];
    foreach (\local_aireader\manager\openai_translator::supported_languages() as $code => $name) {
        $defaultlanguageoptions[$code] = $name;
    }
    foreach (\local_aireader\manager\asset_manager::enabled_languages() as $code) {
        if (!isset($defaultlanguageoptions[$code])) {
            $defaultlanguageoptions[$code] = \local_aireader\manager\openai_translator::language_display_name($code);
        }
    }
    $settings->add(new admin_setting_configselect(
        'local_aireader/default_language',
        get_string('setting_defaultlanguage', 'local_aireader'),
        get_string('setting_defaultlanguage_desc', 'local_aireader', $CFG->lang ?? 'en'),
        '',
        $defaultlanguageoptions
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/eager_languages_on_save',
        get_string('setting_eagerlanguages', 'local_aireader'),
        get_string('setting_eagerlanguages_desc', 'local_aireader'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/translation_model',
        get_string('setting_translationmodel', 'local_aireader'),
        get_string('setting_translationmodel_desc', 'local_aireader'),
        'gpt-5.6-terra',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtextarea(
        'local_aireader/translation_prompt',
        get_string('setting_translationprompt', 'local_aireader'),
        get_string('setting_translationprompt_desc', 'local_aireader'),
        get_string('default_translation_prompt', 'local_aireader'),
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/translation_endpoint',
        get_string('setting_translationendpoint', 'local_aireader'),
        get_string('setting_translationendpoint_desc', 'local_aireader'),
        'https://api.openai.com/v1/chat/completions',
        PARAM_URL
    ));

    // Section: Transcript & highlighting.
    $settings->add(new admin_setting_heading(
        'local_aireader/heading_transcript',
        get_string('setting_heading_transcript', 'local_aireader'),
        get_string('setting_heading_transcript_desc', 'local_aireader')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/enable_alignment',
        get_string('setting_enablealignment', 'local_aireader'),
        get_string('setting_enablealignment_desc', 'local_aireader'),
        0
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/highlight_in_place',
        get_string('setting_highlightinplace', 'local_aireader'),
        get_string('setting_highlightinplace_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aireader/highlight_interactive',
        get_string('setting_highlightinteractive', 'local_aireader'),
        get_string('setting_highlightinteractive_desc', 'local_aireader'),
        1
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/alignment_model',
        get_string('setting_alignmentmodel', 'local_aireader'),
        get_string('setting_alignmentmodel_desc', 'local_aireader'),
        'whisper-1',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aireader/alignment_endpoint',
        get_string('setting_alignmentendpoint', 'local_aireader'),
        get_string('setting_alignmentendpoint_desc', 'local_aireader'),
        'https://api.openai.com/v1/audio/transcriptions',
        PARAM_URL
    ));
}
