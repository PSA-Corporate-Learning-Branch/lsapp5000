<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

$page_title = 'Snowplow (GDX) Analytics';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Snowplow Analytics</li>
        </ol>
    </nav>

    <div class="row justify-content-md-center">
        <div class="col-md-8">

            <h1 class="mb-4">Snowplow Analytics</h1>

            <p>More formally known as <abbr title="Government Digital Experience">G.D.X.</abbr> Dashboards, Snowplow Analytics
                is a front-end, javascript-based analytics platform that allows us to track <strong>anonymous</strong> usage data for our websites. We can gather and view
                statistics on how many people are visiting what pages, when, and from where; along with detailed information about the devices being used. We <strong>cannot</strong>
                tie this information to any particular user or demographic group.</p>

            <p><a href="https://intranet.qa.gov.bc.ca/analytics" target="_blank" rel="noopener">GDX Analytics Dashboards</a> is the primary way to access our dashboards. Access
                documentation and training resources on that website.
                <strong><a href="https://citz-gdx.atlassian.net/servicedesk/customer/portal/1/group/5" target="_blank" rel="noopener">You have to request access</a></strong>
                to the dashboards to view them. Talk to your supervisor if you think you need access and don't have it before making a request.</p>

            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-globe"></i> Kepler Dashboards</h2>
                </div>
                <div class="card-body">
                    <p>For Kepler, Snowplow is NOT implemented at the server level, but we do have dashboards set up for both sides/domains of it:</p>
                    <ul class="mb-0">
                        <li>
                            <a href="https://gww.bcpublicservice.gov.bc.ca/" target="_blank" rel="noopener">https://gww.bcpublicservice.gov.bc.ca/</a>
                            &mdash; "normal" IDIR-protected side
                        </li>
                        <li>
                            <a href="https://learn.bcpublicservice.gov.bc.ca/" target="_blank" rel="noopener">https://learn.bcpublicservice.gov.bc.ca/</a>
                            &mdash; Public, "Non-IDIR Kepler" or <abbr title="Non-IDIR Kepler">NIK</abbr>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-info-circle"></i> Implementation Notes</h2>
                </div>
                <div class="card-body">
                    <p>If you want a page to be registered and tracked for sites/pages on Kepler (either side), you must <strong>manually</strong> place the javascript snippet below
                        into the source code of each page. If your web site is static HTML, you need to update every page with the code.
                        If you're using a dynamic scripting language like PHP, you should be able to use an include to add it to your pages.</p>

                    <div class="alert alert-info-subtle border-info-subtle mb-0">
                        Snowplow IS enabled at the server level in our PSA Moodle. <strong>You do NOT need to include the javascript snippet in your PSA Moodle courses.</strong>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-code-slash"></i> The Code Snippet</h2>
                </div>
                <div class="card-body">
                    <p>Place the following javascript on your HTML pages, either in the <code>&lt;head&gt;</code> section, or place it at the very
                        bottom of the source code, just above the closing <code>&lt;/body&gt;</code> tag (for performance reasons).</p>

                    <label for="snowplow-code" class="form-label small text-body-secondary">Select all and copy:</label>
                    <textarea id="snowplow-code" class="form-control font-monospace small bg-body-tertiary" rows="16" readonly onclick="this.select()"><script>
;(function(p,l,o,w,i,n,g){if(!p[i]){p.GlobalSnowplowNamespace=p.GlobalSnowplowNamespace||[];
p.GlobalSnowplowNamespace.push(i);p[i]=function(){(p[i].q=p[i].q||[]).push(arguments)
};p[i].q=p[i].q||[];n=l.createElement(o);g=l.getElementsByTagName(o)[0];n.async=1;
n.src=w;g.parentNode.insertBefore(n,g)}}(window,document,"script","https://www2.gov.bc.ca/StaticWebResources/static/sp/sp-2-14-0.js","snowplow"));

var collector = 'spt.apps.gov.bc.ca';
window.snowplow('newTracker','rt',collector, {
    appId: 'Snowplow_standalone_PSA',
    cookieLifetime: 86400 * 548,
    platform: 'web',
    post: true,
    forceSecureTracker: true,
    contexts: {
    webPage: true,
    performanceTiming: true
    }
});
window.snowplow('enableActivityTracking', 30, 30);
window.snowplow('enableLinkClickTracking');
window.snowplow('trackPageView');
</script></textarea>
                    <div class="form-text">Click the text area to select all, then copy with Ctrl+C / Cmd+C.</div>
                </div>
            </div>

        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
