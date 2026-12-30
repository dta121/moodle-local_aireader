# AI Reader for Moodle

[![Moodle Plugin CI](https://github.com/dta121/moodle-local_aireader/actions/workflows/moodle-ci.yml/badge.svg?branch=main)](https://github.com/dta121/moodle-local_aireader/actions/workflows/moodle-ci.yml)

Adds a **"Listen to this content"** audio player to the top of supported
Moodle resources. Learners hit play; the page reads itself.

Audio is generated once by AI, cached in Moodle or your private Amazon S3
bucket, and reused for every student who visits the same activity afterwards. There's no
per-student cost and no waiting on the API at page-load time.

## Screenshots

### Player with karaoke highlighting

![Player playing a mod_page resource with the active sentence highlighted in orange inside the page body](screenshots/player-with-highlight.jpg)

The player sits at the top of the activity. As audio plays, the
currently-narrated sentence lights up inside the original page text —
no duplicated transcript, no layout shift.

### Transcript pane open

![Transcript pane open below the player showing Whisper-aligned segment list with clickable entries](screenshots/player-transcript.jpg)

Learners can also expand a click-to-seek transcript pane below the
player. Used automatically when in-place matching falls below 50% —
typically on translated narrations or pages with embedded video.

## What learners get

- A clean podcast-style player at the top of every Page and Book chapter.
- Play, pause, scrub, skip ±15 seconds, change speed (0.75× to 2×).
- Lock-screen and Bluetooth-headphone controls on mobile.
- "Resume where I left off" the next time they open the same lesson.
- Optional **karaoke-style highlighting** that lights up the words on the
  page as the audio reads them, with a click-to-seek transcript.
- Optional **language picker** — the page is translated and re-narrated in
  whichever languages you've enabled (a checklist of every language the
  OpenAI speech models support).
- Optional **voice picker** — enable two or more OpenAI voices and learners
  choose who reads to them; each voice's audio is generated once and cached
  like everything else.

## What instructors get

- Narration is on by default for every Page and Book chapter — no
  per-activity setup.
- A "Turn off for this page" toggle right on the player for anything that
  shouldn't be read aloud (e.g. mostly-video pages).
- Per-chapter on/off control inside Books.
- A regenerate button when content changes.
- Hidden chapters stay hidden — students can't sneak audio for chapters
  they're not allowed to see.
- **Eight player looks** to match the course design: the full player, a
  one-row slim bar, pill triggers that expand on click, a banner, an
  accordion, and a pill + bottom-docked mini-player whose controls follow
  the learner down long pages.
- Optional **Amazon S3 audio storage** — keep a local copy and mirror audio
  to S3, or offload it after a verified upload. Existing audio transfers in
  the background; learners keep using Moodle's access-controlled player.
- A redesigned settings page: sections with a filter, per-setting
  defaults with one-click reset, and advanced options tucked away.

## What it's good for

- **Accessibility.** Students with low vision, dyslexia, or reading
  difficulties get audio for every page, not just specially-prepared ones.
- **On-the-go learners.** Lessons become listenable on a commute or a walk.
- **ESL students.** Combined with the language picker, every page can be
  available in a learner's native language as both translated text and
  spoken audio.

## Compatibility

The plugin is CI-tested on every push against:

| Moodle | PHP | Database |
|---|---|---|
| 4.5 LTS, 5.0, 5.1, 5.2 | 8.1, 8.2, 8.3, 8.4 | PostgreSQL 15+ or MariaDB 10.11+ |

You'll also need:

- **A Google Cloud API key** for narration — see *Getting a Google API key*
  below.
- *(Optional)* **An OpenAI account and API key** for translation and karaoke
  highlighting — see *Getting an OpenAI API key* below.
- **Moodle cron running** — audio is generated in the background, not
  while a learner is staring at the page.
- **Outbound HTTPS** from the Moodle server to your API endpoint.
- *(Optional S3 storage)* The **AWS SDK for PHP v3**, a private S3 bucket,
  and a server IAM role or other server-managed AWS credentials. See
  [S3 storage setup](docs/s3-storage.md).

## Getting a Google API key

New narration is spoken by Google's Chirp 3 HD voices when **TTS model** is
`chirp3-hd`, the default for new installs.

1. In the [Google Cloud console](https://console.cloud.google.com/), pick a
   project with billing turned on and enable the **Cloud Text-to-Speech API**.
2. Under **APIs & Services → Credentials**, create an API key and restrict it
   to the Cloud Text-to-Speech API.
3. Paste it into *Site administration → Plugins → Local plugins →
   AI Reader → Google API key*.

### Moving an existing site from OpenAI voices

OpenAI shuts down `gpt-4o-mini-tts`, `tts-1` and `tts-1-hd` on **6 January
2027**. Existing recordings keep playing after that, but new ones fail until
you add a Google API key and set **TTS model** to `chirp3-hd`.

- **Nothing is recorded again because of the switch.** A page keeps its audio
  until its text changes or someone clicks Regenerate.
- **Voices keep their names in the player** and are spoken by a similar Google
  voice, so new narration sounds different from older recordings.
- **Some languages have no Chirp 3 HD voice:** Afrikaans, Armenian,
  Azerbaijani, Belarusian, Bosnian, Catalan, Galician, Icelandic, Kazakh,
  Macedonian, Malay, Maori, Nepali, Persian, Tagalog and Welsh. Their existing
  audio still plays, but new audio can't be made.
- **The narration style prompt is not used.** These voices don't take one.

## Getting an OpenAI API key

This plugin uses OpenAI for translation (optional) and Whisper alignment for
the karaoke highlighting (optional), and for narration on sites that still use
an OpenAI speech model. All are paid API services, billed to your OpenAI account by usage —
**there is no free tier the plugin can rely on**.

To set up an account:

1. Create an account at **https://platform.openai.com/signup**.
2. Add a payment method under **Billing**, then add a credit balance.
   $10 is plenty to evaluate the plugin against a few dozen pages; see
   the cost table below for realistic per-asset numbers.
3. Open **Dashboard → API keys**, click **Create new secret key**, and
   copy the `sk-…` value somewhere safe — OpenAI only shows it once.
4. Paste it into *Site administration → Plugins → Local plugins →
   AI Reader → OpenAI API key*.

The same key is reused for OpenAI speech, translation, and Whisper unless you
override the endpoint settings to point at a proxy.

The plugin works with any OpenAI-API-compatible gateway as well (Azure
OpenAI Service, LiteLLM, OpenRouter, vLLM, etc.) — just change the three
endpoint settings to point at your gateway. Outbound calls are locked to
HTTPS; loopback, private, and link-local addresses are blocked.

## Install

1. Install the plugin like any other Moodle local plugin:
   - Drop this directory at `<moodle>/local/aireader/`, **or**
   - Upload the ZIP at *Site administration → Plugins → Install plugins*.

2. Visit *Site administration → Notifications* and complete the upgrade.

3. Open *Site administration → Plugins → Local plugins → AI Reader* and
   fill in:

   - **Google API key** — for narration.
   - *(Optional)* **OpenAI API key** — your `sk-…` key, for translation and
     highlighting.
   - **Default voice** and **TTS model** (defaults work for most sites).
   - *(Optional)* **Voices offered to learners** — tick extra voices to give
     learners a voice picker on the player.
   - *(Optional)* **Languages offered to learners** — tick the languages to
     offer; leave only English ticked to hide the language picker.
   - *(Optional)* **Default narration language** — the language the player
     starts in and lists first. Leave on Automatic to follow the site
     language; set it explicitly if your site language code is a regional
     variant or you want a different starting language.
   - *(Optional)* **Enable Whisper alignment** — turns on the karaoke
     highlighting.

4. Open any Page or Book chapter. The first viewer triggers background
   generation; the audio appears within seconds to a couple of minutes
   depending on length.

That's it. Every learner who opens the same activity afterwards streams
the cached file — no extra API cost.

## Optional Amazon S3 storage

Under **AI Reader → Storage**, choose **S3 mirror** to retain a Moodle copy
while saving audio to S3, or **S3 primary** to remove local files after
verified uploads. Enter the bucket, region and a separate prefix for each
environment. Moodle storage remains the default.

The scheduled sync runs every five minutes and also transfers existing
audio. Upload failures leave local audio playable. The bucket stays private,
and Moodle continues to check access for playback and downloads. AWS keys
are supplied by the server, such as its EC2 IAM role, rather than saved in
plugin settings. See [S3 setup, IAM permissions and migration instructions](docs/s3-storage.md).

## What does this cost to run?

Roughly:

- **~$0.06** per 1000 words of narrated text (OpenAI TTS), one-time per
  page or chapter.
- **~$0.0003** per 1000 words for each translated language, one-time.
- **~$0.006** per minute of audio if you enable karaoke highlighting.
- Each extra **voice** a learner actually requests is another one-time TTS
  generation for that page — the enabled-voices checklist is your budget
  lever.

Multiply by however many of your pages and books learners actually open.
Everything is cached after first render, so a class
of 200 students reading the same chapter costs the same as one.

When S3 storage is enabled, AWS storage, request and data-transfer charges
also apply; the generation cost estimates above exclude these charges.

A built-in **per-asset cap** (default 50,000 characters ≈ 50 minutes of
audio, ~$3) prevents any single page from going wild.

## Privacy

The plugin sends **cleaned activity text** to Google Cloud or the
configured OpenAI endpoint for narration, and to the OpenAI endpoint for
(optional) translation. **No user
identifiers — names, emails, IDs — are sent.**

When optional S3 storage is enabled, generated narration audio is also
sent to the private bucket configured by your site administrator. S3 audio
contains the narrated course content; learner names, emails, playback
positions and listening progress are not uploaded by this feature.

It stores these pieces of per-user data on your Moodle site:

- **Resume positions.** Where each learner last paused.
- **Listened ranges.** The distinct audio ranges each learner played in the
  embedded player when listening-based completion is enabled.
- **Configuration authorship.** Which manager or teacher last toggled
  narration or listening-based completion settings for a given page or chapter.

All are covered by the standard Moodle Privacy API — export, delete-by-user,
and delete-by-context all work out of the box.

## License

GPL v3 or later — see [LICENSE](LICENSE).

## Links

- **Issues & feature requests:** https://github.com/dta121/moodle-local_aireader/issues
- **Release notes:** [CHANGELOG.md](CHANGELOG.md)
- **Source:** https://github.com/dta121/moodle-local_aireader
