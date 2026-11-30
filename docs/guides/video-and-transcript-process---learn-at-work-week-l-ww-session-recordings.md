# Video and transcript process - Learn at Work Week (L@WW) session recordings

Last updated: 2026-11-30 by Nori Sinclair

## Purpose

Use this process to edit, caption and publish L@WW session recordings on the L@WW website each year. Most recordings only need a trim and a file size reduction. A few need more editing.

## Keep in mind for every recording

- **Back up the originals first.** Download the original video, VTT and Word transcript and save them in the session folder in the event's Teams channel before you edit anything. They're archived on the LAN at the event closeout.
- **Privacy:** speakers sign waivers for posting. Watch for an accidental screen share, attendees' names or chat messages, including in the warm-up before the session starts. Trim or cut them, and remove the matching captions. If an attendee unmutes by accident, remove their lines, or show them as "Participant", never by name.
- **Stream gets what you hear. Word gets what you see.** See "Caption and transcript rules" near the end.

## What you need for each session

Each recorded session needs 4 files before it's published.

| Item | Format | Limits and notes | WordPress custom field |
|----|----|----|----|
| Video | MP4 | 720p (HandBrake Fast 720p30). Aim for about 500 MB per hour | `recordingURL` |
| Captions | VTT | Required on every video we publish. Timings must match the trimmed video | `recordingVTT` |
| Poster frame | JPEG | Usually the title slide. 1,280 × 720, about 50 KB | `recordingPoster` |
| Transcript | HTML page | Opens in a new window from the session page. If empty, the page says "No transcript available" | `recordingTranscript` |

**Where recordings are posted:** the files are stored on NIK but only linked from the IDIR-restricted L@WW site, so the video editor doesn't need to do a content review. Sessions with copyrighted content aren't recorded, and their `toBeRecorded` field is left empty.

**Slide deck:** the public deck is posted separately, with the session materials. For the Copilot check of visuals that aren't spoken and for the poster, use the session's own slide deck, not the public version in the ppt folder. It has the speaking notes.

## Steps

### Quick checklist: the order that works

This order works when you don't need to edit the video in Clipchamp. The numbered steps below have the details. With a reasonably clean transcript, cleaning up and trimming takes about an hour per video, not counting video editing.

1. In Stream, check the timestamps and download the originals (video, VTT and Word transcript).
2. Give the PowerPoint and transcripts to Copilot to check over, and decide where to trim.
3. Open the PowerPoint for the thumbnail. Export it as a PNG, then use Squoosh to save it as a JPEG at 75 quality, without resizing, and rename it.
4. When the Copilot check is done, review it as needed and do the cleanup. If there are changes, update the files. Run the script if needed to create the HTML.
5. When the start and end are decided, set up the encode in HandBrake.
6. Check the video with the edited VTT in Media Player.
7. Upload the corrected Stream VTT, if applicable
8. Check the HTML file.
9. Copy the 3 files to the server, and the VTT to WordPress.
10. Check all 4 elements, then make it live on the site.

### 1. Find, secure and back up the recording

1. Open the recording. The quickest way is the Recordings folder in the meeting host's OneDrive (My files, then Recordings). You can also use the past meeting's chat or calendar entry in Teams. Select **Recap**, then **Open in browser**.
2. **Restrict the link** if it hasn't been done yet. By default, attendees can open the unedited recording and transcript. Select **Share**, then **Manage access**. Make sure everyone who edits is on the organizers link, and delete the attendee link. Session leads are usually already organizers.
3. Check whether anyone trimmed the video in Stream or already edited the transcript, so you don't redo their work. A Stream trim changes the times in the downloads (see "Details and troubleshooting").
4. Download all 3 files, because the video download doesn't include the captions:
    - **Video:** select **Download** at the top.
    - **Captions:** open **Video settings**, then **Transcript and captions**. Select **...** beside the transcript and choose **Download** as a VTT file.
    - **Transcript:** download it as a Word document too.
5. Rename all 3 files to the standard file name (see "File names and locations") and save the backups.

### 2. Trim and edit

Most recordings only need the start and end trimmed. Trim to the real start of the session, after the warm-up chat.

1. In Stream, note the time the session starts, and the time it ends if you want to cut the end too. Don't trim in Stream itself: it doesn't cut the file, and it changes the times in the downloaded captions.
2. You'll trim in HandBrake while you compress (step 3). HandBrake can't add fades, so if you want a fade out, such as over music at the end, trim in Clipchamp instead.
3. If the recording needs more than a trim, such as removing a break, breakout rooms or a private conversation, or zooming in on the speakers, use Clipchamp (see "Editing in Clipchamp" under "Details and troubleshooting"). Note each cut and why, because cuts in the middle also change the caption timings.

### 3. Compress

1. Open [HandBrake](https://handbrake.fr/) (free to download) and drag in the video file. To compress several videos at once, open the folder instead. Choose your saved preset. The first time, set one up (see "Setting up HandBrake" under "Details and troubleshooting").
2. Set the start and end of the range to trim the video at the same time. Change the range type from Chapters to Seconds so you can type exact times. Leave 1 second of padding before and after the start and end times you noted in Stream.
3. Check that the format is MP4, choose the destination folder, then select Start Encode.
4. Check the file size. An hour-long video shouldn't be much over 500 MB.
5. Play the result before posting. Check the start point, and check the audio and video quality at a few points.

### 4. Fix the captions after trimming

HandBrake and Clipchamp don't change the separate VTT file, so shift the captions to match the trimmed video. If you only trimmed the end, you don't need to shift anything.

1. Keep a corrected copy of the untrimmed VTT for Stream. Upload it to Stream (**Video settings**, then **Transcript and captions**, then **Upload**) so Stream and the website have the same fixes.
2. Make a second copy for the website. Shift every caption earlier by the trim amount, and remove captions that fall in sections you cut. For a simple shift, upload the VTT to Copilot and ask it to subtract the time. Check that the result still starts with `WEBVTT` and that the timings are right.
3. Remove any empty captions.
4. Check the sync. Put the VTT in the same folder as the trimmed video, open the video in Windows Media Player and check a few places.

### 5. Make the poster frame

Use the session's title slide:

1. Open the session's PowerPoint file and select the title slide. Select **File**, then **Export**, then **Change File Type**, and choose **PNG**. Select **Save As** and choose **Just This One**. Copying and pasting the slide can cause a decoding error in Squoosh.
2. A 16:9 slide exports at 1,280 × 720, the same size as the video. A 4:3 slide exports at 960 × 720.
3. Open the PNG in [Squoosh](https://squoosh.app/). Don't resize it. Save it as a JPEG at 75 quality, which comes out at about 50 KB.
4. Rename it to the standard file name. It's quicker to make all the posters in one batch, or make each one while you have the slide deck open to check the transcript.

If there's no PowerPoint file, use a still from the video or a promotional image.

### 6. Make the transcript page

The transcript is an HTML page that the theme links next to the video player. The script `make_transcript.py`, in the [tools/video folder of the L@WW theme on GitHub](https://github.com/PSA-Corporate-Learning-Branch/wp-latww2026/tree/main/tools/video), makes it from the Word transcript. It also makes the website copy of the captions, with the speaker's name at each speaker change. It only needs [Python](https://www.python.org/).

1. Fix the Word transcript so it matches the corrected captions. The Word download always comes from the original Teams transcript. It only includes fixes made in Stream's own transcript editor, not a VTT you uploaded, even if you download it afterwards. So make the same fixes in both. Delete anything you trimmed from the video, such as the chat before the session starts.
2. Add what viewers need to see but isn't said, in square brackets on its own line, such as [Slide: 3 pillars of compassionate leadership]. To find it, give Copilot the slide deck and the Word transcript and ask it to list slide text that isn't spoken. See "Caption and transcript rules".
3. Add a heading with Word's Heading 1 style at each main part of the session, such as Welcome, Panel discussion, Questions and Wrap-up. Use Heading 2 for parts inside a part, such as the steps of a model. The script turns the headings into a linked contents list at the top of the page, and shows when each part starts in the video.
4. Explain each acronym in square brackets the first time it's said, such as "SDPR [Ministry of Social Development and Poverty Reduction]". Check the long form with the presenters or the slides rather than guessing. This goes in the transcript only, not the captions.
5. Delete short agreement that interrupts another speaker, such as "Yeah.", "Mhm." or "Exactly.", and join that speaker's words back together. Keep agreement that adds something, such as an answer to a question. Leave it in the captions.
6. Put the script, the Word document and the VTT file in one folder. Right-click in the folder, select **Open in Terminal** and run: `python make_transcript.py "transcript.docx" --vtt "captions.vtt" --title "Session title" --date "Tuesday, October 27, 2026"`. Use the shifted VTT from step 4. The script uses it for the time beside each heading and for the website captions, which it keeps to 2 lines of about 42 characters. A caption too long for 2 lines is split in 2.
7. Check the speaker names the script lists when it finishes. To fix a middle initial or a nickname, run it again with `--name "Name as listed=Correct name"`, such as `--name "Godofredo Lanuza=Gods Lanuza"`. Save each session's full command so you can run it again.
8. Open the HTML file in a browser and read it over. Check that the contents links go to the right parts and that the heading times match the trimmed video.
9. Rename both new files to match the session's other files, such as `LWW2026-2-CompassionateLeadership-20261027.html`. The captions file the script makes ends in `_website.vtt`.

If Python won't run, see "Details and troubleshooting".

### 7. Upload the files

1. In File Explorer, go to `Network > kepler.dmz > NonSSOLearning > latww > latww2026` for public files (NIK). See "File names and locations".
2. Copy the video into `video`, the poster into `img\thumbnails` and the transcript into `html`. Upload the VTT file to the WordPress media library. Use the website copy the script makes. Don't put the VTT on NIK: browsers won't load captions from a different site than the page. Copy the VTT file's link from the media library for step 8.
3. Open each file's web address in your browser to check that it loads. Paste each link into a scratch file, such as a Notepad file, so they're ready for step 8. In Windows, you can also press the Windows logo key + V to see your clipboard history.

### 8. Add the recording to the session page

1. In WordPress, open the session page in edit mode.
2. Fill in the custom fields `recordingURL`, `recordingVTT`, `recordingPoster` and `recordingTranscript` with the full file links. recordingVTT gets the WordPress media link. The other three get NIK links.
3. Update the page and log out of WordPress. Then open both the session page and the Session Recordings page with ?nocache=1 at the end of the address, and reload the normal addresses. The live site caches pages (see the theme readme).
4. Play the video on the session page and turn on captions.
5. Check the Session Recordings page (`/latww2026/video-index/`). Any page with a `recordingURL` shows up there automatically.

### 9. Create the LearningHUB course

Create one LearningHUB course listing for the year's recordings, following the general LearningHUB documentation for adding a course. Session pages tell people the videos will be listed there. Starting in 2026, the recordings aren't registered in ELM. The class listing goes straight from the LearningHUB to the L@WW website, and views are tracked through the URL and Matomo campaigns instead. It can be created early, as long as it stays inactive until the videos are posted. In 2026, it also hosted the event evaluation survey report from CHEFS. See the [2026 course listing](https://gww.bcpublicservice.gov.bc.ca/lsapp/course.php?id=20261119132313471) (IDIR required).

## Final check before publishing

Captions aren't done until a person has reviewed them.

- Played the full video with captions turned on
- Names, numbers, acronyms and technical terms are correct
- Speakers are identified
- Useful sound labels are included, such as [music] or [laughs]
- Captions match the speech, including after the trim
- Transcript is linked and follows the caption and transcript rules
- Transcript has headings, a contents list with start times, and an explanation of each acronym the first time it's said
- Video, captions and transcript are available to the right people (public or IDIR)

## Caption and transcript rules

**Stream gets what you hear. Word gets what you see.**

| Add this | In the captions (VTT) | In the transcript (Word) |
|----|----|----|
| Corrected words, names and terms | Yes | Yes |
| Speaker names | Yes | Yes |
| Sounds, such as [laughs] or [music] | Yes | Yes |
| Slide and on-screen descriptions | No | Yes |
| Clarifications, such as a correct name in brackets | No | Yes |
| Headings, such as Questions | No | Yes |
| Explanations of acronyms, such as "PSA [BC Public Service Agency]" | No | Yes |
| Short agreement that interrupts a speaker, such as "Yeah." or "Mhm." | Yes | No |

- Transcribe what is said, and don't correct grammar or "clean up" what someone meant ([W3C: Transcribing audio to text](https://www.w3.org/WAI/media/av/transcribing/)). Leave out "um", coughs and false starts.
- If you can't make out what someone says, write [unclear] rather than guessing. For words in another language that weren't transcribed, use … or a note such as [Greeting in Lək̓ʷəŋiʔnəŋ]. Check speakers' bios for the spelling of names and places.
- If a speaker uses the wrong name, keep it in the captions. In the transcript, add the correct name after it, such as "Thanks, Sarah [Sandra Lee]."
- If the recording starts mid-sentence, start the captions with "…" and add a note in the transcript, such as [The recording starts partway through the introduction.]
- Describe visuals that matter and aren't spoken, such as a chart's key point, text on screen, poll results or a gesture. Skip slides the speaker reads aloud and decorative images. The transcript can also link to the slide deck.
- Put music lyrics between music notes, such as ♪ lyrics ♪.
- The video player doesn't show chapters, so use headings in the transcript instead. The script shows when each part starts in the video.
- The recordings don't have audio description, so slide content that isn't spoken is described in the transcript instead. The recordings page and each session page say so beside the video. WCAG 2.1 AA (success criterion 1.2.5) expects audio description when important visual content isn't spoken. To avoid needing it, ask presenters to read out or describe each slide, including text, images, polls and results, and include this in the speaker guidance and the tech rehearsal.
- Presenters can make their fixes in Stream or in Word. Either way, the same fixes go into both the VTT and the Word document. Check the two against each other before publishing.

## Details and troubleshooting

### Setting up HandBrake

Start from the Fast 720p30 preset, change these settings, then select **Save New Preset** so you only set them once:

- **Summary tab:** tick **Web Optimized**, so the video starts playing before the whole file downloads.
- **Dimensions tab:** set **Cropping** to **None** and **Anamorphic** to **None**. Final Dimensions should show 1,280 × 720 at 16:9. Automatic cropping can cut off dark areas above and below the speakers.
- **Subtitles tab:** remove **Foreign Audio Scan**. The captions come from the separate VTT file.
- **Chapters tab:** turn off chapter markers. The L@WW video player doesn't use them.
- **Save As:** check that the file name matches the session's other files.

### Correcting captions in Stream

Presenters can correct the captions in the browser player. Select **Transcript** on the right, point to a text block and select **Edit**. Select **Done**, then play that part again to check the timing. If there are no captions, open **Video settings**, then **Transcript and captions**, and select **Generate**.

### If someone trimmed the video in Stream

The downloaded VTT and Word times then count from their trim point, not from the start of the file. To find the shift, note when a phrase in the middle of a sentence ends in the full recording, then compare it with the same caption in the VTT. Don't use the first caption: it may start late if the opening words weren't transcribed. Remove the Stream trim before you upload a corrected VTT, so the captions use the full recording's timeline.

### Editing in Clipchamp

- Open Clipchamp from the [Stream video hub](https://bcgov.sharepoint.com/_layouts/15/videohub.aspx) (IDIR required), select **New blank project** and import the recording from OneDrive (browse by People to find it). **Edit in Clipchamp** from OneDrive may only open a blank page. Clipchamp brings in the video only, not the captions.
- If you'll split the video or add transitions, right-click the clip and select **Detach audio** first. Transitions fade the sound, but a detached audio track stays continuous. If you've already split it, add the original recording again, detach its audio, line its waveform up with the edited clips and mute the clips.
- To zoom in on the speakers:
    - Before you split anything, note the timestamps where the view should change. Pauses in the audio and the speaker highlight in Teams help.
    - Add the recording to the timeline twice and mute the audio on one copy.
    - Split the timeline at each change first, then crop. If the view doesn't change much, make one track for each view, so every crop matches. For a side panel, 530 × 610 pixels worked in 2026.
    - Keep transitions simple, such as a 1-second hard wipe: left when you zoom in and right when you zoom out. End with a 1-second fade out.
    - Play through the whole timeline before you export, and check the transitions, crops and audio sync.
- Export to your computer at 1080p. Keep the tab open while it renders, which can take about 15 minutes.
- Avoid Adobe Premiere for these recordings. Exports take too long.

### Other caption tools

- **Subtitle Edit** ([desktop app](https://github.com/SubtitleEdit/subtitleedit/releases) or [online version](https://www.nikse.dk/subtitleedit/online)) gives more control than Copilot for timing changes and corrections.
- **VLC** ([official VLC website](https://www.videolan.org/vlc/)) can load a separate VTT file to check the sync.
- If captions show as white on white in Media Player, go to Windows Settings > Accessibility > Captions and choose a style with a background, such as White on black. This only changes your computer, not the file.

### If the session used CART

- Make sure Teams transcription is turned on during the session. Live CART captions aren't saved in Teams.
- Start the captions from the Teams transcript, not the CART file. It's easier.
- Request the CART file from the provider as TXT and save it in the L@WW folders.
- Use it to check the auto-generated captions. For example, give Copilot the CART file and the Teams transcript and ask it to list where they differ.

### If Python won't run

- If Windows says Python wasn't found, type `py` instead of `python`. If that doesn't work, go to Settings, then Apps, then Advanced app settings, then App execution aliases, and turn off the python.exe and python3.exe entries.
- Optional settings: `--session-url` adds a link back to the session page and `--full-names` uses full names every time. The notes at the top of the script list the others.
- Without Python, use Copilot. Give it the edited Word transcript and a finished transcript page from a past session (in the html folder on NIK) and ask for a page in the same format. Then give it the VTT and ask it to add the speaker's name at each speaker change without changing the timings. Check both carefully, because the results can vary.

## Reference

### File names and locations

Use one naming pattern for every file in a session, with a short version of the session title:

`LWW[year]-[session number]-[ShortSessionName]-[YYYYMMDD]`

For example: `LWW2026-2-CompassionateLeadership-20261027`

- Use exactly the same name for every file in a session.
- The session number is the session's order in the week, such as 1 for the opening remarks and keynote.
- The date is the session date.

The session's slide decks and handouts use the same short name. Before 2026, files used `LatWW` and the full session title, such as `LatWW2024-2-SpeakUpCultureInTheBCPublicService-20241007`.

The files go in `kepler.dmz\NonSSOLearning\latww\latww2026` (NIK), in the `video`, `img\thumbnails`, `html` and `ppt` subfolders. Captions go in the WordPress media library instead. On the web, the `NonSSOLearning` folder is `https://learn.bcpublicservice.gov.bc.ca`, so the video folder is `https://learn.bcpublicservice.gov.bc.ca/latww/latww2026/video/`. A WordPress media link includes the year and month it was uploaded, such as `.../uploads/sites/14/2026/11/...`.

**Upload VTT files to WordPress (Media), not to NIK.** Browsers only load a caption file from the same site as the page. If the file is on another site, or its link redirects to another site, the captions disappear with no error message. In 2024, the captions were first saved next to the videos on NIK and didn't work, so they were moved into WordPress.

## Useful links

- [W3C: Transcribing audio to text](https://www.w3.org/WAI/media/av/transcribing/)
- [W3C: Transcripts](https://www.w3.org/WAI/media/av/transcripts/)
- [Section508.gov: Captions and transcripts](https://www.section508.gov/create/captions-transcripts/)
- [AVO guide to online presenting](https://bcgov.sharepoint.com/:w:/t/08487/ESJXQhKJ4yJEsxZU1J0Zm4sBNqZXqRpk_nUKGKILW2NZPA?e=2PDjHb) (IDIR required)

## Related resources

- [L@WW WordPress theme on GitHub](https://github.com/PSA-Corporate-Learning-Branch/wp-latww2026): the README covers the session page custom fields and caption links
- [Video Embedding guide in LSApp](https://gww.bcpublicservice.gov.bc.ca/lsapp/documentation/github-doc.php?path=docs%2Fguides%2Fvideo-embedding.md) (IDIR required)
- "Editing transcripts and captions" training deck (Teams, Stream and CART) - Melissa Wallace
- "Transcript and CART checklist" - Melissa Wallace (both saved in the 2026 L@WW session resources)

