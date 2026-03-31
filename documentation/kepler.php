<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$authUser = getCurrentUser();

// Get people with Kepler access
$keplerPeople = $db->query("
    SELECT IDIR, Name, preferred_name, last_name FROM people
    WHERE kepler = '1' AND Status = 'Active'
    ORDER BY Name
")->fetchAll(PDO::FETCH_ASSOC);

// Get iStore designees
$iStorePeople = $db->query("
    SELECT IDIR, Name, preferred_name, last_name FROM people
    WHERE iStore = '1' AND Status = 'Active'
    ORDER BY Name
")->fetchAll(PDO::FETCH_ASSOC);

// Disk space (may not be available on all hosts)
$diskFree = null;
$diskPath = '/';
if (function_exists('disk_free_space')) {
    $bytes = @disk_free_space($diskPath);
    if ($bytes !== false) {
        if ($bytes >= 1073741824) {
            $diskFree = number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            $diskFree = number_format($bytes / 1048576, 2) . ' MB';
        } else {
            $diskFree = number_format($bytes / 1024, 2) . ' KB';
        }
    }
}

// Build email template for current user
$userName = displayName($authUser);
$userIdir = $authUser['IDIR'] ?? '';
$userEmail = $authUser['Email'] ?? '';

$page_title = 'Kepler Server Access';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Kepler Server Access</li>
        </ol>
    </nav>

    <h1 class="mb-4">Kepler Server Access</h1>

    <?php if ($diskFree) : ?>
        <div class="alert alert-success-subtle border-success-subtle">Available disk space: <strong><?= $diskFree ?></strong></div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- About Kepler -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-server"></i> About Kepler</h2>
                </div>
                <div class="card-body">
                    <p>Kepler is the web server that hosts course content managed by the Corporate Learning Branch. It is a Windows-based IIS server split into two parts:</p>

                    <ol>
                        <li class="mb-2">
                            <strong>\Learning</strong> &mdash; directories at
                            <code>https://gww.bcpublicservice.gov.bc.ca/learning/</code>
                            <br><small class="text-body-secondary">Requires IDIR authentication</small>
                        </li>
                        <li>
                            <strong>\NonSSOLearning</strong> &mdash; directories at
                            <code>https://learn.bcpublicservice.gov.bc.ca/</code>
                            <br><small class="text-body-secondary">Publicly accessible</small>
                        </li>
                    </ol>

                    <p>Kepler is managed by the
                        <a href="https://insider.gww.gov.bc.ca/corporate-services/">Corporate Services Division</a>.
                    </p>

                    <h3 class="h6 mt-4">Mapping the Drive</h3>
                    <ul class="mb-0">
                        <li><code>\\Kepler.dmz\Learning</code></li>
                        <li><code>\\Kepler.dmz\NonSSOLearning</code></li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Current Access -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-people"></i> Current Access</h2>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary small">Write access via security group <code>PSA_w_ELM_prod_C</code></p>

                    <?php if (empty($keplerPeople)) : ?>
                        <p class="text-body-secondary">No people currently flagged with Kepler access.</p>
                    <?php else : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($keplerPeople as $p) : ?>
                            <li class="list-group-item px-0">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($p['IDIR']) ?>" class="text-decoration-none">
                                    <?= htmlspecialchars(displayName($p)) ?>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <h3 class="h6 mt-4">Non-CLB Staff with Access</h3>
                    <p class="text-body-secondary small mb-1">As of 2024-03-26:</p>
                    <ul class="small">
                        <li>James Avery &mdash; TES ELM Systems support</li>
                        <li>Mandeep Sidhu &mdash; PSA Recruitment Support Clerk, HR Ops</li>
                    </ul>

                    <!--
                    Original list provided by Corp. Services 2023-03-22:
                    Avery, James | Dzenkiw, Randy | Haggett, Allan | Lane, Richard
                    McQuinn, Nancy | Mitchell, Shannon | Nielsen, Kristine | Novak, Ben
                    Pendray, Juliet | Price, Jeff | Sandor, David | Sidhu, Mandeep
                    Sinclair, Nori | Stewart, Ory | Swoveland, Britt
                    -->
                </div>
            </div>
        </div>

        <!-- New Request -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-envelope"></i> New Request</h2>
                </div>
                <div class="card-body">
                    <p>Corporate Learning designated iStore submitters may make requests through a permissible portal.</p>
                    <p class="text-body-secondary small">Any Director may also submit these requests via email to the IT Service Request address.</p>

                    <?php if (!empty($iStorePeople)) : ?>
                    <h3 class="h6">Designated iStore Submitter<?= count($iStorePeople) > 1 ? 's' : '' ?></h3>
                    <ul class="mb-3">
                        <?php foreach ($iStorePeople as $p) : ?>
                        <li>
                            <a href="<?= $base ?>/person.php?id=<?= urlencode($p['IDIR']) ?>" class="text-decoration-none">
                                <?= htmlspecialchars(displayName($p)) ?>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <a class="btn btn-primary w-100 mb-3"
                       href="mailto:ItServiceRequest@gov.bc.ca?BCC=Corporatelearning.admin@gov.bc.ca&amp;subject=Request%3A%20Add%20user%20to%20PSA_w_ELM_prod_C%20on%20Kepler&amp;body=Dear%20IT%20Service%20Request%20Team%2C%0D%0A%0D%0APlease%20add%3A%0D%0A%0D%0A<?= rawurlencode($userName) ?>%20(<?= rawurlencode($userIdir) ?>)%20<?= rawurlencode($userEmail) ?>%0D%0A%0D%0Ato%20security%20group%20PSA_w_ELM_prod_C%20on%20Kepler.%0D%0A%0D%0AThank%20you%2C%0D%0A%0D%0AThe%20Corporate%20Learning%20Branch">
                        <i class="bi bi-send"></i> Send New Request
                    </a>

                    <div class="alert alert-warning-subtle border-warning-subtle small">
                        If the button doesn't open your email client, copy the template below and send it to
                        <a href="mailto:ItServiceRequest@gov.bc.ca">ItServiceRequest@gov.bc.ca</a>
                    </div>

                    <label for="template" class="form-label small">Request Template</label>
                    <textarea id="template" class="form-control form-control-sm" rows="9" readonly>Dear IT Service Request Team,

Please add:

<?= htmlspecialchars($userName) ?> (<?= htmlspecialchars($userIdir) ?>) <?= htmlspecialchars($userEmail) ?>

to security group PSA_w_ELM_prod_C on Kepler.

Thank you,

The Corporate Learning Branch</textarea>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
