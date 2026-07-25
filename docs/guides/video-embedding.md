# Video Embedding Guide

Our document server called "[Kepler](kepler.md)" is used to host video files.

Kepler is split into two partitions, one is IDIR protected, the other is open to the public:

- **IDIR-protected:** `https://gww.bcpublicservice.gov.bc.ca/learning/`
- **NIK** (Non-IDIR Kepler) is fully public: `https://learn.bcpublicservice.gov.bc.ca`

In order to host a video on Kepler, you'll need a few things. This is more work than publishing to other platforms, but it's worth the effort.

## You'll Need

1. **Video file**
   - Ensure an appropriate mix of AV quality and file size.
   - Inquire for assistance in transcoding/compressing your files.
   - If your video file is greater than 500 MB in size, please take steps to compress it. If you are downloading from MS Stream, use the 480p download. A lot depends on the context, but an hour-long video shouldn't be much larger than 500 MB.
2. **Caption file** — The "VTT" format is most widely recognized. There are other formats, but prefer VTT.
3. **Poster frame** — A small JPEG image that is a still from the video (if not a promotional image). File size should not exceed 100 KB; should be about 480p dimensions.
4. **HTML file to embed into** — Please do not link directly to a video file. We are required to support captions on all videos we publish, and the only way to do that in this context is to embed the video file together with the caption file within an HTML file (or other web page, e.g. Moodle or WordPress).
5. **A content review** to determine if public access is an option.

## Steps

1. Upload your video and caption files to an appropriate folder depending on your use-case.
2. View the file(s) directly in your browser so you know you've got the right link(s).
3. Copy the embed code (iframe) from the video provider and paste it into your page. There is no in-app embed-code generator.
4. Paste the embed code into an HTML page (hosted on Kepler/NIK or elsewhere).

## Embed Code Format

The embed code follows this pattern:

```html
<video controls poster="https://example.com/poster.jpg">
  <source src="https://example.com/video.mp4" type="video/mp4">
  <track src="https://example.com/captions.vtt" kind="captions" srclang="en" label="English">
  Your browser does not support the video tag.
</video>
```

- The `poster` attribute is optional but recommended — it shows a still image before the video plays.
- The `<track>` element is required for accessibility — it provides captions for hearing-impaired viewers.
- Always include the fallback text for browsers that don't support the `<video>` tag.
