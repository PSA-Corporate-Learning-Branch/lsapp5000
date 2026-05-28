<?php
require_once __DIR__ . '/includes/auth.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$userPartners = hubGetUserPartners();

// If user has exactly one partner, redirect straight to their dashboard
if (count($userPartners) === 1) {
    header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $userPartners[0]['id']);
    exit;
}

$page_title = 'Partner Portal';
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">LearningHUB Partner Portal</h1>
                <p class="text-body-secondary mb-0">Manage your courses on the LearningHUB</p>
            </div>

            <?php if (count($userPartners) > 1) : ?>
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Your Partners</h2>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($userPartners as $partner) : ?>
                            <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partner['id'] ?>"
                               class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                                <span class="fw-semibold"><?= htmlspecialchars($partner['name']) ?></span>
                                <span class="badge bg-primary">Manage</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php elseif (hubGetAuthenticatedIdir()) : ?>
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No partner accounts found</p>
                        <p class="text-body-secondary mb-4">
                            You are not currently listed as a contact for any learning partner.
                            If you believe this is an error, please contact the Corporate Learning Branch.
                        </p>
                    </div>
                </div>
            <?php else : ?>
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">Welcome</p>
                        <p class="text-body-secondary mb-4">
                            Please sign in with your IDIR credentials to manage your partner courses.
                        </p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <h2 class="h5 mb-3">Become a Learning Partner</h2>
                    <p class="text-body-secondary">
                        Are you interested in becoming a Corporate Learning Partner and adding courses
                        to the LearningHUB catalogue?
                    </p>
                    <a href="<?= $hubBase ?>/partners/new-partner-form.php" class="btn btn-primary">
                        Request Partnership
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
