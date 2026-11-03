<?php

/** @var array<string, mixed> $migrationChecklist */
/** @var bool $migrationCompleted */
/** @var Closure(string): string $e */
$notifications = $migrationChecklist['admin_notifications'] ?? null;
?>
<?php if ($notifications !== null) : ?>
<section class="card mb-4" aria-labelledby="admin-notifications-heading">
    <div class="card-header">
        <h2 id="admin-notifications-heading" class="h5 mb-0">Admin notifications</h2>
    </div>
    <div class="card-body">
        <?php if (!$notifications['enabled']) : ?>
            <p class="mb-0">
                <?= $migrationCompleted ? 'Admin notification emails were not requested.' : 'Admin notification emails are off. Use Change selection to turn them on.' ?>
            </p>
        <?php else : ?>
            <p>
                <strong><?= count($notifications['recipients']) ?> <?= count($notifications['recipients']) === 1 ? 'email' : 'emails' ?>
                <?= $migrationCompleted ? 'queued for delivery.' : 'will be queued when you move the courses.' ?></strong>
                Each person receives one email. If they belonged to multiple selected partners, their email names all of those partners.
            </p>
            <?php if ($notifications['skipped'] !== []) : ?>
                <div class="alert alert-warning">
                    <p>These people cannot be emailed because they have no valid email address:</p>
                    <ul>
                        <?php foreach ($notifications['skipped'] as $recipient) : ?>
                            <li><?= $e((string)$recipient['name']) ?> — <?= $e((string)$recipient['reason']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="mb-0">
                        <?= $migrationCompleted ? 'Please notify them separately.' : 'Update their person records and review again, or notify them separately. Their access will still be retired.' ?>
                    </p>
                </div>
            <?php endif; ?>
            <?php if ($notifications['recipients'] !== []) : ?>
                <details class="mb-3">
                    <summary><?= $migrationCompleted ? 'Recipients queued by this migration' : 'Review recipients' ?> (<?= count($notifications['recipients']) ?>)</summary>
                    <div class="table-responsive position-relative mt-2">
                        <table class="table">
                            <thead>
                                <tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Former partners</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($notifications['recipients'] as $recipient) : ?>
                                    <tr>
                                        <th scope="row"><?= $e((string)$recipient['name']) ?></th>
                                        <td><?= $e((string)$recipient['email']) ?></td>
                                        <td><?= $e(implode('; ', array_column($recipient['source_partners'], 'name'))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
                <?php $exampleRecipient = $notifications['recipients'][0];
                $exampleEmail = partnerMigrationAdminEmail($exampleRecipient, $migrationChecklist['target']['name'], $notifications['dashboard_url']); ?>
                <details>
                    <summary>Example email to <?= $e((string)$exampleRecipient['name']) ?></summary>
                    <div class="border rounded p-3 mt-2">
                        <p><strong>Subject:</strong> <?= $e($exampleEmail['subject']) ?></p>
                        <div class="migration-email-preview"><?= $exampleEmail['body_html'] ?></div>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
