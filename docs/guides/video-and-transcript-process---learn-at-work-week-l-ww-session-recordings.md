# Video and transcript process - Learn at Work Week (L@WW) session recordings

Last updated: 2026-11-18 by Nori Sinclair

> **Draft:** this process is still being tested and some steps aren't filled in yet. Check with the L@WW team before you rely on it.

## Purpose

Use this process to edit, caption and publish L@WW session recordings on the L@WW website each year. Most recordings only need a trim and a file size reduction. A few need more editing.

The overall flow is:

1.  The session is recorded in Teams and saved in the meeting organizer's OneDrive.
2.  Edit the transcript for accuracy in Stream (this preserves timestamps linked with video).
3.  Trim the start and end to clean up the timeline.
4.  Make other edits as needed in Clipchamp (open it from the video in Stream).
5.  Download the edited video and VTT file.
6.  Run the video through HandBrake (a free, open-source program you download and install) to reduce its size.
7.  Make the poster/thumbnail image and the HTML transcript.
8.  Add the video, VTT file, poster and transcript to the server (NIK).
9.  Add the file links to the session page fields in WordPress. The Session Recordings page updates automatically.
10. Create one LearningHUB course listing for the year's recordings. It can be created earlier, as long as it stays inactive until the videos are posted.

## Keep in mind for every recording

These apply to every session.

- **Back up the recordings after the event.** As part of the post-event work, download the original video and transcript for each session to the L@WW folders (see step 1).
- **Trimming in Stream doesn't cut the file.** It only changes what viewers see.
- **Describe important visuals in the transcript, not every slide.** WCAG 2.1 AA asks for a description of visual information that's needed to understand the content and isn't in the audio.
  - Describe: a chart's key point, text on screen that isn't spoken and names shown on screen.
  - Skip: slides the speaker reads or explains aloud, and decorative images.
  - Keep slide notes out of the captions. The transcript can also link to the slide deck on the L@WW site.
- **Verbal errors:** transcribe what is said accurately, and don't correct grammar or other mistakes ([W3C: Transcribing audio to text](https://www.w3.org/WAI/media/av/transcribing/), [W3C: Transcripts](https://www.w3.org/WAI/media/av/transcripts/)).
  - Leave out non-substantive words, such as "um", coughs and false starts.
  - Use \[unintelligible\] for speech you can't make out.
  - In the transcript only, add clarifications in \[square brackets\], as long as it's clear they weren't said.
  - If a speaker uses the wrong name, keep it in the captions. In the transcript, add the correct name after it, such as "Thanks, Sarah \[Sandra Lee\]."
- **Chapters:** the video player on the L@WW site doesn't show chapters. Use headings in the transcript instead. Moodle does support chapters.
- **Privacy:** speakers sign waivers for posting. Before posting, watch for privacy issues such as an accidental screen share, attendees' names or chat messages. Cut or blur them in Clipchamp, and remove the matching captions.

## What you need for each session

Each recorded session needs 5 files before it's published.

| Item | Format | Limits and notes | WordPress custom field |
|----|----|----|----|
| Video | MP4 | 720p (HandBrake Fast 720p30). Aim for about 500 MB per hour | `recordingURL` |
| Captions | VTT | Required on every video we publish. Timings must match the trimmed video | `recordingVTT` |
| Poster frame | JPEG | A still from the video or a promotional image. About 480p, 100 KB or less | `recordingPoster` |
| Transcript | HTML page | Opens in a new window from the session page. If empty, the page says "No transcript available" | `recordingTranscript` |
| Web page to embed in | WordPress session page | The L@WW theme builds the video player from the fields above. Don't link straight to the video file | Not applicable |

**Where recordings are posted:** the files are stored on NIK, but they're only linked from the L@WW site, which is IDIR-restricted. The video editor doesn't need to do a content review. Sessions with copyrighted content aren't recorded. They have the `toBeRecorded` field left empty.

## Steps

### 1. Find, secure and back up the recording

1.  Open Teams and go to the past meeting's chat or calendar entry. If you can't find the recording there, go to the Recordings folder in the meeting host's OneDrive (My files, then Recordings).
2.  Select **Recap**, then open the recording.
3.  Select **Watch in browser** or **Open in browser**. The recording is saved in OneDrive for a regular meeting, or in SharePoint for a channel meeting.
4.  **Restrict the link.** By default, attendees can open the unedited recording and uncorrected transcript.
    1.  In the video player, select **Share**, then **Manage access**. There are 2 links: one for organizers and one for attendees.
    2.  Make sure everyone who needs to edit is on the organizers link.
    3.  Delete the attendee link.
5.  **Back up the originals.** Download the original video and transcript to the L@WW folders before you edit anything.
6.  Correct the transcript in the browser player (see "Correct the transcript in Stream" below). Editing the transcript also updates the playback captions.
7.  Download the edited video (720p or higher if you're given a choice) and the captions as a VTT file.

**Correct the transcript in Stream (before you download):**

1.  Open the video in OneDrive or SharePoint in the browser player.
2.  Select **Transcript** on the right.
3.  Point to a text block and select **Edit**.
4.  Correct spelling, punctuation, names, numbers, acronyms and technical terms. Make sure the speaker's name shows.
5.  Add useful sound labels, such as \[laughter\] or \[music\].
6.  Select **Done**, then play that part again to check the timing.

If there are no captions, generate them first: open the video in the browser, select **Video settings**, open **Transcript and captions**, select **Generate** and choose the spoken language if asked.

Keep the speaker's meaning. Don't "clean up" what a person meant to say.

**Caption tips:**

- Put music lyrics between music notes, such as ♪ lyrics ♪.
- Add non-word sounds, such as \[laughter\] or \[applause\].
- Auto-generated captions from YouTube, Stream or Teams usually need cleaning up.

**What goes where:**

| Add this | In Stream (captions) | In the transcript only |
|----|----|----|
| Corrected words, names and terms | Yes | Comes from the captions |
| Correct speaker names | Yes | Comes from the captions |
| Sounds, such as \[laughter\] or \[music\] | Yes | Comes from the captions |
| Slide and on-screen descriptions | No | Yes |
| Clarifications, such as a correct name in brackets | No | Yes |
| Headings, such as Q&A | No | Yes |

**Access and backups:**

- L@WW has a Teams channel for each event, plus an admin channel.
- Save the backups in the session folders in the event's channel. They're archived on the LAN as part of the event closeout.
- Session leads usually edit the transcripts and are usually already organizers on the recordings.
- Add anyone else who's helping to the organizers link by hand (see "Restrict the link" above).

**To download, in the browser player:**

- **Video:** select **Download** at the top.
- **Captions:** open **Video settings**, then **Transcript and captions**. Select **...** beside the transcript and choose **Download** as a VTT file.
- **Backup:** also download the transcript as a Word document. It's easier for people to read.

### 2. Trim and edit

Most recordings only need the start and end trimmed, such as waiting-room time before the host begins and the closing after the session ends.

**Tools:**

- **HandBrake:** trim the start and end while you encode (see step 3). This is the fastest option for most recordings. HandBrake is a free, open-source and widely used video converter. Download it from the [official HandBrake website](https://handbrake.fr/).
- **VLC:** a free, open-source video player. Download it from the [official VLC website](https://www.videolan.org/vlc/). Use it instead of the built-in Windows player because it shows the exact time down to milliseconds, steps frame by frame and can load a separate VTT file. This makes it easier to find the trim point and check that the captions match.
- **Clipchamp:** use this when a recording needs more changes than a trim.
- **Avoid Adobe Premiere** for these recordings. Exports take too long.
- **Don't rely on trimming in Stream.** It only changes what viewers see. It doesn't cut the video file.

**Steps:**

1.  If the caption timing is off after trimming, play the video in VLC and note the exact start time. You'll need it to shift the caption timings.
2.  For the few sessions that need more editing, use Clipchamp. Note each cut you make and why, because cuts in the middle also change the caption timings.

**More editing** includes removing a break, breakout rooms or a private conversation, and zooming in on part of the recording.

### 3. Compress

1.  Open the video in HandBrake and choose the **Fast 720p30** preset.
2.  Set the start and end of the range to trim the video at the same time.
3.  Export the video as MP4.
4.  Check the file size. An hour-long video shouldn't be much over 500 MB.
5.  Play the result in VLC before posting. Check the start point, and check the audio and video quality at a few points.

### 4. Fix the captions after trimming

**After you trim the video:** HandBrake and Clipchamp don't change a separate VTT file, so do this after any trim that removes time from the start or middle. If you only trimmed the end, you don't need to shift anything.

1.  For more precise control, use Subtitle Edit to fix the VTT file. Use the [desktop app](https://github.com/SubtitleEdit/subtitleedit/releases) or the [online version](https://www.nikse.dk/subtitleedit/online). For simple shifts, you can use Microsoft Copilot, which may be easier for general edits: upload the VTT file and ask it to make the timing changes. Check that the result still starts with WEBVTT and that the timings haven't changed unless you asked for that.
2.  If you trimmed the start, shift every caption timing earlier by the same amount. Remove captions that fall in sections you cut. Otherwise, captions will run ahead of or behind the speaker.
3.  Make any other caption corrections in Subtitle Edit.
4.  Save the file as VTT, starting with the line `WEBVTT`.
5.  Play the full video with captions turned on and check that they match the speech.

**If the session used CART:**

- Start the captions from the Teams transcript, not the CART file. It's easier.
- Make sure Teams transcription is turned on during the session. Live CART captions aren't saved in Teams.
- Request the CART file from the provider as TXT and save it in the L@WW folders.
- Use the CART file to check the auto-generated captions. For example, give Copilot the CART file and the Teams transcript and ask it to list where they differ.

Publish the website copy of the captions that the transcript script makes in step 6. It adds the speaker's name at each speaker change, because most browsers don't show the names stored in Stream's VTT file.

### 5. Make the poster frame

The fastest way is to use the session's title slide:

1.  Open the session's PowerPoint file and copy the title slide.
2.  Paste it into [Squoosh](https://squoosh.app/).
3.  Select **Resize** and set the width to 720, with the aspect ratio preserved.
4.  Download the image as a JPEG. Check that it's 100 KB or less.

If there's no PowerPoint file, use a still from the video or a promotional image.

### 6. Make the transcript page

The transcript is a separate HTML page that people read on their own time. It doesn't need timings. Check that it:

- matches all spoken words
- names the speaker each time the speaker changes, with their full name the first time and first name after that
- describes important sounds in brackets, such as \[applause\]
- describes important on-screen actions and text that aren't spoken, such as \[Text on screen: Q3 Revenue\]
- breaks long text into short paragraphs under clear headings, with lists where they help
- uses descriptive link text instead of raw URLs
- has a proper heading structure (H1, H2) and declares the language (`lang="en-CA"`)

The theme already puts the transcript link next to the video player.

**Make the page with the transcript script.** The script `make_transcript.py` is in the [tools/video folder of the L@WW theme on GitHub](https://github.com/PSA-Corporate-Learning-Branch/wp-latww2026/tree/main/tools/video). It turns the Stream Word transcript into a formatted transcript page. It also makes a website copy of the captions with the speaker's name at each speaker change. It only needs Python, with nothing else to install.

1.  Install [Python](https://www.python.org/) if you don't have it.
2.  In Stream, download the corrected transcript as a Word document.
3.  In Word, add what viewers need to see but isn't said (see "What goes where" in step 1):
    - slide and on-screen descriptions on their own line, in square brackets, such as \[Slide: 3 pillars of compassionate leadership\]
    - clarifications in square brackets, such as "Thanks, Sarah \[Sandra Lee\]"
    - headings for long sessions, using Word's Heading 1 style, such as Questions
4.  Download the script. In VS Code, open a terminal in its folder and run: `python make_transcript.py "transcript.docx" --vtt "captions.vtt" --title "Session title" --date "Tuesday, October 27, 2026"`. Use the VTT file from step 4, with timings that match the trimmed video.
5.  Check the speaker names the script lists when it finishes. If a name is wrong, add it to `SPEAKER_NAMES` near the top of the script and run it again.
6.  Open the HTML file in a browser and read it over.
7.  Rename both new files to match the session's other files, such as `LatWW2026-2-BringingCompassionateLeadershipToLife-20261027.html` and `.vtt`. The captions file the script makes ends in `_website.vtt`.

**If you can't run Python,** use Microsoft Copilot:

1.  Give it the edited Word transcript and a finished transcript page from a past session, such as one in the html folder on NIK. Ask it to make a transcript page in the same format.
2.  Give it the VTT file. Ask it to add the speaker's name at the start of the caption each time the speaker changes, without changing the timings.
3.  Check both against the checklist above, because the results can vary.

Optional settings: `--session-url` adds a link back to the session page and `--full-names` uses full names every time. The page doesn't show times when it's made from the Word document, because those times are from the untrimmed recording. A sample made from the Compassionate Leadership transcript is in the same folder.

This script replaces the older ones, `convert_vtt_to_html.py` and `2026-11-18 vtt_to_transcript.py`. The oldest one doesn't work with 2026 Teams caption files.

### 7. Upload the files

1.  In File Explorer, go to `Network > kepler.dmz > NonSSOLearning > latww > latww2026` for public files (NIK). See "File names and locations".
2.  Copy the video into `video`, the poster into `img\thumbnails` and the transcript into `html`. Upload the VTT file to the WordPress media library.
3.  Open each file's web address in your browser to check that it loads.

### 8. Add the recording to the session page

1.  In WordPress, open the session page in edit mode.
2.  Fill in the custom fields `recordingURL`, `recordingVTT`, `recordingPoster` and `recordingTranscript` with the full file links.
3.  Update the page, then open it with `?nocache=1` at the end of the address and reload the normal address. The live site caches pages (see the theme readme).
4.  Play the video on the session page and turn on captions.
5.  Check the Session Recordings page (`/latww2026/video-index/`). Any page with a `recordingURL` shows up there automatically.

### 9. Create the LearningHUB course

Create one LearningHUB course listing for the year's recordings. Session pages tell people the videos will also be listed in the LearningHUB. See the [2024 course listing](https://gww.bcpublicservice.gov.bc.ca/lsapp/course.php?id=20250618155736) for an example (IDIR required).

You can create the listing before the recordings are ready, as long as it stays inactive until the videos are posted. In 2026, the listing also hosts the event evaluation survey, so it's created earlier.

To create it, follow the general LearningHUB documentation for adding a course (and class).

## Final check before publishing

Captions aren't done until a person has reviewed them.

- Played the full video with captions turned on
- Names, numbers, acronyms and technical terms are correct
- Speakers are identified
- Useful sound labels are included, such as \[music\] or \[laughter\]
- Captions match the speech, including after the trim
- Transcript is linked and meets the checklist in step 6
- Video, captions and transcript are available to the right people (public or IDIR)

## Reference

### How the L@WW site shows videos

The L@WW theme builds the video player from the session page's custom fields.

- **Session page** (`page.php`): shows a "Session recording" heading, the video player and a link to the transcript when `recordingURL` has a value.
- **Session Recordings page** (`page-video-index.php`, template "Video Index"): lists every page with a `recordingURL` as a card with the video, date and time, short description, speakers and a transcript button.
- **Before the event:** each session page says whether it will be recorded, based on the `toBeRecorded` field.

The theme produces the same pattern as the LSApp video embedding guide:

    <video controls poster="[recordingPoster]">  <source src="[recordingURL]" type="video/mp4">  <track src="[recordingVTT]" kind="captions" srclang="en" label="English">  Your browser does not support the video tag.</video>

If you ever embed a video outside the theme, such as on a Kepler HTML page, use this pattern with full file links. Always include the `<track>` element and the fallback text.

#### Troubleshooting

**Caption corrections are missing.** Corrections made in the downloaded Word transcript don't change the timestamped captions connected to the video in Stream. To fix it:

1.  Use Copilot to merge the Word corrections into the original VTT file without changing the timings.
2.  Upload the merged VTT file back to the video in Stream (**Video settings**, then **Transcript and captions**, then **Upload**).
3.  Start the process from there with the corrected VTT file. Stream and the website then use the same corrected captions.

This happened in 2026, and the merged file was tested in 4 formats. What the tests showed:

- Stream shows speaker names from VTT voice tags as plain text, such as `<v Sharma McLevich, Anita HLTH:EX>`.
- Most browsers don't show names from voice tags, so viewers on the website can't see who is speaking.
- Stream ignores caption size settings such as `size:60%`.

### File names and locations

The 2024 examples in the theme readme follow one naming pattern for every file in a session:

`LatWW[year]-[session number]-[SessionTitleNoSpaces]-[YYYYMMDD]`

For example: `LatWW2024-2-SpeakUpCultureInTheBCPublicService-20241007`

| File | NIK network folder (2024) | 2024 example | 2024 sizes |
|----|----|----|----|
| Video | `kepler.dmz\NonSSOLearning\latww\latww2024\video` | `...-20241007.mp4` | 115 to 548 MB |
| Captions | `WordPress media library (not NIK)` | `...-20241007.vtt` | 71 to 207 KB |
| Poster frame | `kepler.dmz\NonSSOLearning\latww\latww2024\img\thumbnails` | `...-20241007.jpg` | 28 to 32 KB |
| Transcript | `kepler.dmz\NonSSOLearning\latww\latww2024\html` | `...-20241007.html` | 34 to 96 KB |

On the web, the `NonSSOLearning` folder is NIK: `https://learn.bcpublicservice.gov.bc.ca`. For example, the `latww\latww2024\video` folder is `https://learn.bcpublicservice.gov.bc.ca/latww/latww2024/video/`. For 2026, use a `latww2026` folder with the same `video`, `img\thumbnails` and `html` subfolders.

**Upload VTT files to WordPress (Media), not to NIK.** Browsers only load a caption file from the same site as the page. If the file is on another site, or its link redirects to another site, the captions disappear with no error message. In 2024, the captions were first saved next to the videos on NIK and didn't work, so they were moved into WordPress.

The theme's `latww_caption_url()` function in `functions.php` keeps caption links working if the site's domain changes. If the site moves to a new domain, add the new domain to the list in that function.

To check captions on a video page: press F12, go to the Network tab, filter by `vtt` and refresh. The caption file should load with status 200. A redirect (301 or 302) or a blocked request means the link points to a different site.

- Use exactly the same name for every file in a session.
- The session number is the session's order in the week, such as 1 for the opening remarks and keynote.
- The date is the session date.

### Other platforms

- **Moodle:** you can upload VTT files, including chapters, with the video. See [Moodle's Video documentation](https://docs.moodle.org/404/en/Video).
- **YouTube:** clean up auto-generated captions and transcripts before you publish.

## Useful links

- [W3C: Transcribing audio to text](https://www.w3.org/WAI/media/av/transcribing/)
- [W3C: Transcripts](https://www.w3.org/WAI/media/av/transcripts/)
- [Section508.gov: Captions and transcripts](https://www.section508.gov/create/captions-transcripts/)
- [AVO guide to online presenting](https://bcgov.sharepoint.com/:w:/t/08487/ESJXQhKJ4yJEsxZU1J0Zm4sBNqZXqRpk_nUKGKILW2NZPA?e=2PDjHb) (IDIR required)
- [Subtitle Edit online](https://www.nikse.dk/subtitleedit/online) and [Subtitle Edit downloads](https://github.com/SubtitleEdit/subtitleedit/releases)

## Related resources

- [L@WW WordPress theme on GitHub](https://github.com/PSA-Corporate-Learning-Branch/wp-latww2026): the README covers the session page custom fields and caption links
- [Video Embedding guide in LSApp](https://gww.bcpublicservice.gov.bc.ca/lsapp/documentation/github-doc.php?path=docs%2Fguides%2Fvideo-embedding.md) (IDIR required)
- "Editing transcripts and captions" training deck (Teams, Stream and CART) - Melissa Wallace
- "Transcript and CART checklist" - Melissa Wallace (both saved in the 2026 L@WW session resources)
