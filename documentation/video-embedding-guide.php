<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

$page_title = 'Video Embedding Guide';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Video Embedding Guide</li>
        </ol>
    </nav>

    <div class="row">
        <div class="col-md-6">

            <h1 class="mb-4">Video Embedding Guide</h1>

            <p>Our document server called "<a href="<?= $base ?>/documentation/github-doc.php?path=docs/guides/kepler.md">Kepler</a>" is used to host video files.</p>
            <p>Kepler is split into two partitions, one is IDIR protected, the other is open to the public:</p>
            <ul>
                <li>IDIR-protected: <code>https://gww.bcpublicservice.gov.bc.ca/learning/</code></li>
                <li><abbr title="Non-IDIR Kepler">NIK</abbr> (Non-IDIR Kepler) is fully public: <code>https://learn.bcpublicservice.gov.bc.ca</code></li>
            </ul>
            <p>In order to host a video on Kepler, you'll require a few things. This is more work than publishing
                to other platforms, but it's worth the effort.</p>

            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">You'll Need</h2>
                </div>
                <div class="card-body">
                    <ol class="mb-0">
                        <li class="mb-2"><strong>Video file</strong>
                            <ul>
                                <li>Ensure an appropriate mix of AV quality and file size.</li>
                                <li>Inquire for assistance in transcoding/compressing your files.</li>
                                <li>If your video file is greater than 500 MB in size, please take steps
                                    to compress it. If you are downloading from MS Stream, use the 480p download.
                                    A lot depends on the context, but an hour-long video shouldn't be much larger than
                                    500 MB.</li>
                            </ul>
                        </li>
                        <li class="mb-2"><strong>Caption file</strong> &mdash; The "VTT" format is most widely recognized. There are other formats, but prefer VTT.</li>
                        <li class="mb-2"><strong>Poster frame</strong> &mdash; A small JPEG image that is a still from the video (if not a promotional image).
                            File size should not exceed 100 KB; should be about 480p dimensions.</li>
                        <li class="mb-2"><strong>HTML file to embed into</strong> &mdash; Please do not link directly to a video file. We are required to support
                            captions on all videos we publish, and the only way to do that in this context is to embed the
                            video file together with the caption file within an HTML file (or other web page, e.g. Moodle or WordPress).</li>
                        <li><strong>A content review</strong> to determine if public access is an option.</li>
                    </ol>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Steps</h2>
                </div>
                <div class="card-body">
                    <ol class="mb-0">
                        <li>Upload your video and caption files to an appropriate folder depending on your use-case.</li>
                        <li>View the file(s) directly in your browser so you know you've got the right link(s).</li>
                        <li>Come here and paste your links into the form and get your embed code.</li>
                        <li>Paste the embed code into an HTML page (hosted on Kepler/NIK or elsewhere).</li>
                        <li>Profit.</li>
                    </ol>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <h2 class="mb-4">Embed Code Tool</h2>

            <div class="card mb-4">
                <div class="card-body">
                    <p class="text-body-secondary small">
                        This tool requires JavaScript to generate the embed code. Fill in the URLs below and click
                        "Generate Embed Code" to produce the HTML snippet.
                    </p>

                    <form id="videoForm">
                        <div class="mb-3">
                            <label for="videoUrl" class="form-label">Video URL</label>
                            <input type="url" class="form-control" id="videoUrl" name="videoUrl" placeholder="https://example.com/video.mp4" required>
                        </div>

                        <div class="mb-3">
                            <label for="posterUrl" class="form-label">Poster URL</label>
                            <input type="url" class="form-control" id="posterUrl" name="posterUrl" placeholder="https://example.com/poster.jpg">
                        </div>

                        <div class="mb-3">
                            <label for="captionUrl" class="form-label">Caption URL</label>
                            <input type="url" class="form-control" id="captionUrl" name="captionUrl" placeholder="https://example.com/captions.vtt">
                        </div>

                        <div class="mb-3">
                            <label for="embedCode" class="form-label">Embed Code</label>
                            <textarea class="form-control font-monospace small" id="embedCode" name="embedCode" rows="6" readonly
                                      onclick="this.select()" placeholder="Generated code will appear here"></textarea>
                            <div class="form-text">Click the text area to select all, then copy with Ctrl+C / Cmd+C.</div>
                        </div>

                        <button type="button" class="btn btn-primary w-100" id="generateBtn" disabled>Generate Embed Code</button>
                        <noscript><div class="alert alert-warning mt-2">This tool requires JavaScript to be enabled.</div></noscript>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!--
    JavaScript is required here to build the embed code string from form inputs.
    This cannot be done server-side because the user needs to iterate and preview
    without submitting the form. CLAUDE.md exception: interactive client-side tool.
-->
<script>
(function () {
    var videoUrl = document.getElementById('videoUrl');
    var posterUrl = document.getElementById('posterUrl');
    var captionUrl = document.getElementById('captionUrl');
    var embedCode = document.getElementById('embedCode');
    var btn = document.getElementById('generateBtn');

    if (!videoUrl || !btn) return;
    btn.disabled = false;

    btn.addEventListener('click', function () {
        var video = videoUrl.value;
        var poster = posterUrl.value;
        var caption = captionUrl.value;

        if (!video) return;

        var code = '<video controls' + (poster ? ' poster="' + poster + '"' : '') + '>\n';
        code += '  <source src="' + video + '" type="video/mp4">\n';
        if (caption) {
            code += '  <track src="' + caption + '" kind="captions" srclang="en" label="English">\n';
        }
        code += '  Your browser does not support the video tag.\n</video>';

        embedCode.value = code;
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
