<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// --- Data queries ---

$activeCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE Status = 'Active'")->fetchColumn();
$totalCoursesCount = $db->query("SELECT COUNT(*) FROM courses")->fetchColumn();

$upcomingClassesTotal = $db->query("
    SELECT COUNT(*) FROM classes WHERE StartDate >= date('now')
")->fetchColumn();

$upcomingClasses30 = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE StartDate >= date('now') AND StartDate <= date('now', '+30 days')
")->fetchColumn();

$totalClassesCount = $db->query("SELECT COUNT(*) FROM classes")->fetchColumn();

$teamPeopleCount = $db->query("
    SELECT COUNT(*) FROM people
    WHERE Status = 'Active' AND Role IS NOT NULL
      AND Role NOT IN ('External', 'Internal')
")->fetchColumn();
$externalPeopleCount = $db->query("
    SELECT COUNT(*) FROM people WHERE Status = 'Active' AND Role = 'External'
")->fetchColumn();

$hubCoursesCount = $db->query("
    SELECT COUNT(*) FROM courses
    WHERE Status = 'Active'
      AND LOWER(HUBInclude) = 'yes'
      AND LearningHubPartner IS NOT NULL
")->fetchColumn();

$teamsList = $db->query("
    SELECT t.id, t.name, COUNT(p.IDIR) as member_count
    FROM teams t
    LEFT JOIN people p ON p.Role = t.id AND p.Status = 'Active'
    WHERE t.is_branch = 1
    GROUP BY t.id
    ORDER BY t.sort_order
")->fetchAll();

$topicsList = $db->query("
    SELECT t.name, COUNT(c.CourseID) as course_count
    FROM topics t
    LEFT JOIN courses c ON c.topic_id = t.id AND c.Status = 'Active'
    GROUP BY t.id, t.name
    ORDER BY course_count DESC, t.name
")->fetchAll();

$deliveryMethodsList = $db->query("
    SELECT dm.name, COUNT(c.CourseID) as course_count
    FROM delivery_methods dm
    LEFT JOIN courses c ON c.delivery_method_id = dm.id AND c.Status = 'Active'
    GROUP BY dm.id, dm.name
    ORDER BY course_count DESC, dm.name
")->fetchAll();

$audiencesList = $db->query("
    SELECT a.name, COUNT(c.CourseID) as course_count
    FROM audiences a
    LEFT JOIN courses c ON c.audience_id = a.id AND c.Status = 'Active'
    GROUP BY a.id, a.name
    ORDER BY course_count DESC, a.name
")->fetchAll();

$partnersList = $db->query("
    SELECT p.id, p.name, COUNT(c.CourseID) as course_count
    FROM partners p
    LEFT JOIN courses c ON c.LearningHubPartner = p.id AND c.Status = 'Active'
    WHERE p.status = 'active' AND p.name != 'Unknown'
    GROUP BY p.id, p.name
    ORDER BY course_count DESC, p.name
")->fetchAll();

$platformsList = $db->query("
    SELECT p.name, COUNT(c.CourseID) as course_count
    FROM platforms p
    INNER JOIN courses c ON c.Platform = p.name AND c.Status = 'Active'
    GROUP BY p.id, p.name
    HAVING course_count > 0
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Enrolment over time — last 12 months
$enrolmentRaw = $db->query("
    SELECT strftime('%Y-%m', StartDate) as month,
           SUM(COALESCE(Enrolled, 0)) as total_enrolled
    FROM classes
    WHERE StartDate >= date('now', '-11 months', 'start of month')
      AND StartDate < date('now', '+1 month', 'start of month')
    GROUP BY strftime('%Y-%m', StartDate)
    ORDER BY month
")->fetchAll();

$enrolmentByMonth = [];
for ($i = -11; $i <= 0; $i++) {
    $m = date('Y-m', strtotime("first day of $i months"));
    $enrolmentByMonth[$m] = 0;
}
foreach ($enrolmentRaw as $row) {
    if (isset($enrolmentByMonth[$row['month']])) {
        $enrolmentByMonth[$row['month']] = (int)$row['total_enrolled'];
    }
}
$enrolmentMonths = array_keys($enrolmentByMonth);
$enrolmentValues = array_values($enrolmentByMonth);
$enrolmentMax = max(1, max($enrolmentValues));
$enrolmentNiceMax = ceil($enrolmentMax / 10) * 10;
$totalEnrolment = array_sum($enrolmentValues);

$teamCount = count(array_filter($teamsList, fn($t) => $t['id'] !== 'ExecutiveDirector'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PSA Corporate Learning — Presentation</title>
    <link href="<?= $base ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= $base ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root {
            --slide-bg: #fff;
            --text-primary: #1a1a2e;
            --text-muted: #6c757d;
            --accent: #4361ee;
            --accent-light: #e8ecff;
            --shadow-sm: 0 2px 8px rgba(0,0,0,0.06);
            --shadow-md: 0 8px 30px rgba(0,0,0,0.08);
            --shadow-lg: 0 16px 50px rgba(0,0,0,0.10);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --slide-bg: #1a1a2e;
                --text-primary: #e8e8f0;
                --text-muted: #9a9ab0;
                --accent: #7b8cff;
                --accent-light: #2a2a4a;
                --shadow-sm: 0 2px 8px rgba(0,0,0,0.2);
                --shadow-md: 0 8px 30px rgba(0,0,0,0.25);
                --shadow-lg: 0 16px 50px rgba(0,0,0,0.3);
            }
        }

        * { box-sizing: border-box; }

        html {
            scroll-snap-type: y mandatory;
            scroll-behavior: smooth;
        }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
        }

        body {
            margin: 0;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: var(--slide-bg);
            color: var(--text-primary);
            overflow-x: hidden;
        }

        /* --- Slides --- */
        .slide {
            min-height: 100vh;
            scroll-snap-align: start;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 4rem 2rem;
            position: relative;
        }

        .slide-inner {
            max-width: 960px;
            width: 100%;
        }

        /* --- Reveal animations --- */
        .reveal {
            opacity: 0;
            transform: translateY(40px);
            transition: opacity 0.8s ease, transform 0.8s ease;
        }

        .reveal.visible {
            opacity: 1;
            transform: translateY(0);
        }

        .reveal-delay-1 { transition-delay: 0.1s; }
        .reveal-delay-2 { transition-delay: 0.2s; }
        .reveal-delay-3 { transition-delay: 0.3s; }
        .reveal-delay-4 { transition-delay: 0.4s; }
        .reveal-delay-5 { transition-delay: 0.5s; }
        .reveal-delay-6 { transition-delay: 0.6s; }

        @media (prefers-reduced-motion: reduce) {
            .reveal {
                opacity: 1;
                transform: none;
                transition: none;
            }
        }

        /* --- Typography --- */
        .slide-title {
            font-size: clamp(2rem, 5vw, 3.5rem);
            font-weight: 700;
            letter-spacing: -0.02em;
            margin-bottom: 0.5rem;
        }

        .slide-subtitle {
            font-size: clamp(1rem, 2.5vw, 1.4rem);
            color: var(--text-muted);
            font-weight: 400;
        }

        .hero-title {
            font-size: clamp(2.5rem, 7vw, 5rem);
            font-weight: 800;
            letter-spacing: -0.03em;
            line-height: 1.1;
        }

        .hero-subtitle {
            font-size: clamp(1.1rem, 3vw, 1.6rem);
            color: var(--text-muted);
            font-weight: 300;
            margin-top: 1rem;
        }

        /* --- Stat cards --- */
        .stat-card {
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.1);
            border-radius: 16px;
            padding: 2.5rem 2rem;
            text-align: center;
            box-shadow: var(--shadow-md);
            transition: box-shadow 0.3s ease, transform 0.3s ease;
        }

        @media (prefers-reduced-motion: no-preference) {
            .stat-card:hover {
                box-shadow: var(--shadow-lg);
                transform: translateY(-4px);
            }
        }

        .stat-number {
            font-size: clamp(2.5rem, 6vw, 4rem);
            font-weight: 800;
            line-height: 1;
            color: var(--accent);
        }

        .stat-label {
            font-size: 1rem;
            color: var(--text-muted);
            margin-top: 0.5rem;
            font-weight: 500;
        }

        .stat-detail {
            font-size: 0.85rem;
            color: var(--text-muted);
            opacity: 0.7;
            margin-top: 0.25rem;
        }

        /* --- Team cards --- */
        .team-card {
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.1);
            border-radius: 16px;
            padding: 1.5rem 2rem;
            box-shadow: var(--shadow-md);
            text-align: center;
            min-width: 160px;
        }

        .team-card-count {
            font-size: 2.8rem;
            font-weight: 800;
            line-height: 1;
            color: var(--accent);
        }

        .team-card-suffix {
            font-size: 1rem;
            font-weight: 400;
            color: var(--text-muted);
            margin-left: 0.2em;
        }

        .team-card-name {
            font-size: 1.15rem;
            font-weight: 600;
            color: var(--text-primary);
            margin-top: 0.5rem;
        }

        /* --- List cards --- */
        .list-card {
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.1);
            border-radius: 16px;
            box-shadow: var(--shadow-md);
            overflow: hidden;
        }

        .list-card-header {
            padding: 1.25rem 1.5rem;
            font-weight: 600;
            font-size: 1.1rem;
            border-bottom: 1px solid rgba(128,128,128,0.08);
        }

        .list-card-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem 1.5rem;
            border-bottom: 1px solid rgba(128,128,128,0.05);
        }

        .list-card-item:last-child { border-bottom: none; }

        .list-card-item-name {
            color: var(--text-primary);
        }

        .list-card-item-count {
            font-weight: 700;
            color: var(--accent);
            font-size: 1.1rem;
        }

        /* --- Chart --- */
        .chart-card {
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.1);
            border-radius: 16px;
            padding: 2rem;
            box-shadow: var(--shadow-md);
        }

        /* --- Scroll indicator --- */
        .scroll-hint {
            position: absolute;
            bottom: 2rem;
            left: 50%;
            transform: translateX(-50%);
            color: var(--text-muted);
            opacity: 0.5;
            font-size: 0.85rem;
            text-align: center;
        }

        @media (prefers-reduced-motion: no-preference) {
            .scroll-hint i {
                display: inline-block;
                animation: bounce 2s ease infinite;
            }

            @keyframes bounce {
                0%, 100% { transform: translateY(0); }
                50% { transform: translateY(6px); }
            }
        }

        /* --- Back link --- */
        .back-link {
            position: fixed;
            top: 1rem;
            left: 1rem;
            z-index: 100;
            color: var(--text-muted);
            text-decoration: none;
            font-size: 0.85rem;
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.15);
            border-radius: 8px;
            padding: 0.4rem 0.75rem;
            box-shadow: var(--shadow-sm);
            transition: opacity 0.2s;
        }

        .back-link:hover { opacity: 0.7; }

        /* --- Delivery / audience mini-cards --- */
        .mini-card {
            background: var(--slide-bg);
            border: 1px solid rgba(128,128,128,0.1);
            border-radius: 12px;
            padding: 1.5rem 1rem;
            text-align: center;
            box-shadow: var(--shadow-sm);
        }

        .mini-card-number {
            font-size: 2rem;
            font-weight: 700;
            color: var(--accent);
        }

        .mini-card-label {
            font-size: 0.85rem;
            color: var(--text-muted);
            margin-top: 0.25rem;
        }

        /* --- Word cloud --- */
        .word-cloud {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            align-items: center;
            gap: 0.5rem 1.25rem;
        }

        .word-cloud-item {
            display: inline-flex;
            align-items: baseline;
            gap: 0.35em;
            padding: 0.3em 0.6em;
            border-radius: 8px;
            white-space: nowrap;
            transition: background 0.2s;
        }

        .word-cloud-item:hover {
            background: var(--accent-light);
        }

        a.word-cloud-item {
            text-decoration: none;
            color: inherit;
        }

        .word-cloud-label {
            font-weight: 600;
            color: var(--text-primary);
            line-height: 1.2;
        }

        .word-cloud-count {
            font-weight: 700;
            color: var(--accent);
            opacity: 0.7;
        }
    </style>
</head>
<body>

<a href="<?= $base ?>/" class="back-link"><i class="bi bi-arrow-left"></i> Dashboard</a>

<!-- ===== SLIDE 1: Hero ===== -->
<section class="slide">
    <div class="slide-inner text-center">
        <div class="reveal">
            <p class="hero-title">PSA Corporate Learning</p>
        </div>
        <div class="reveal reveal-delay-2">
            <p class="hero-subtitle">By the numbers</p>
        </div>
    </div>
    <div class="scroll-hint reveal reveal-delay-4">
        <i class="bi bi-chevron-down"></i><br>
        Scroll
    </div>
</section>

<!-- ===== SLIDE 2: At a Glance ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">At a Glance</p>
        </div>
        <div class="row g-4 justify-content-center">
            <div class="col-sm-6 col-lg-4">
                <div class="stat-card reveal reveal-delay-1">
                    <p class="stat-number"><?= number_format($activeCoursesCount) ?></p>
                    <p class="stat-label">Active Courses</p>
                    <p class="stat-detail"><?= number_format($totalCoursesCount) ?> total</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-4">
                <div class="stat-card reveal reveal-delay-2">
                    <p class="stat-number"><?= number_format($upcomingClassesTotal) ?></p>
                    <p class="stat-label">Upcoming Classes</p>
                    <p class="stat-detail"><?= number_format($upcomingClasses30) ?> in 30 days</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-4">
                <div class="stat-card reveal reveal-delay-3">
                    <p class="stat-number"><?= number_format($hubCoursesCount) ?></p>
                    <p class="stat-label">LearningHUB Courses</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-4">
                <div class="stat-card reveal reveal-delay-4">
                    <p class="stat-number"><?= number_format($teamPeopleCount) ?></p>
                    <p class="stat-label">Team Members</p>
                    <p class="stat-detail"><?= number_format($externalPeopleCount) ?> external</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-4">
                <div class="stat-card reveal reveal-delay-5">
                    <p class="stat-number"><?= $teamCount ?></p>
                    <p class="stat-label">Teams</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ===== SLIDE 3: Our Teams ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Our Teams</p>
            <p class="slide-subtitle"><?= number_format($teamPeopleCount) ?> team members across <?= $teamCount ?> teams</p>
        </div>
        <div class="d-flex flex-wrap gap-4 justify-content-center">
            <?php $delay = 0; foreach ($teamsList as $team) :
                if ($team['id'] === 'ExecutiveDirector') {
                    continue;
                }
                $delay++;
                ?>
                <div class="team-card reveal reveal-delay-<?= min($delay, 6) ?>">
                    <p class="team-card-count"><?= $team['member_count'] ?><span class="team-card-suffix">colleagues</span></p>
                    <p class="team-card-name"><?= htmlspecialchars($team['name']) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 4: Enrolment ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Enrolment*</p>
            <p class="slide-subtitle">These numbers are not 100% accurate but are decent ballpark numbers.</p>
        </div>
        <div class="chart-card reveal reveal-delay-2">
            <?php if ($totalEnrolment === 0) : ?>
                <p class="text-center" style="color: var(--text-muted);">No enrolment data available</p>
            <?php else :
                $cW = 860;
                $cH = 260;
                $mL = 55;
                $mR = 10;
                $mT = 24;
                $mB = 40;
                $svgW = $cW + $mL + $mR;
                $svgH = $cH + $mT + $mB;
                $barCount = count($enrolmentValues);
                $barGroupW = $cW / $barCount;
                $barW = $barGroupW * 0.55;
                $barPad = ($barGroupW - $barW) / 2;
                ?>
            <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="w-100" style="max-height: 340px;"
                 role="img" aria-label="Bar chart of class enrolment. Total: <?= number_format($totalEnrolment) ?>.">
                <?php for ($g = 0; $g <= 4; $g++) :
                    $yVal = ($enrolmentNiceMax / 4) * $g;
                    $yPos = $mT + $cH - ($cH * ($yVal / $enrolmentNiceMax));
                    ?>
                    <line x1="<?= $mL ?>" y1="<?= $yPos ?>"
                          x2="<?= $mL + $cW ?>" y2="<?= $yPos ?>"
                          stroke="currentColor" stroke-opacity="0.08" />
                    <text x="<?= $mL - 8 ?>" y="<?= $yPos + 4 ?>"
                          text-anchor="end" fill="currentColor" font-size="12" opacity="0.45">
                        <?= number_format($yVal) ?>
                    </text>
                <?php endfor; ?>

                <?php foreach ($enrolmentValues as $idx => $val) :
                    $barH = $enrolmentNiceMax > 0 ? ($val / $enrolmentNiceMax) * $cH : 0;
                    $x = $mL + $idx * $barGroupW + $barPad;
                    $y = $mT + $cH - $barH;
                    $monthLabel = date('M', strtotime($enrolmentMonths[$idx] . '-01'));
                    $isCurrentMonth = ($enrolmentMonths[$idx] === date('Y-m'));
                    ?>
                    <rect x="<?= $x ?>" y="<?= $y ?>"
                          width="<?= $barW ?>" height="<?= max($barH, 0) ?>"
                          fill="var(--accent, #4361ee)" opacity="<?= $isCurrentMonth ? '0.9' : '0.55' ?>" rx="4" />
                    <?php if ($val > 0) : ?>
                    <text x="<?= $x + $barW / 2 ?>" y="<?= $y - 6 ?>"
                          text-anchor="middle" fill="currentColor" font-size="11" opacity="0.6">
                        <?= number_format($val) ?>
                    </text>
                    <?php endif; ?>
                    <text x="<?= $x + $barW / 2 ?>" y="<?= $mT + $cH + 16 ?>"
                          text-anchor="middle" fill="currentColor" font-size="12"
                          opacity="<?= $isCurrentMonth ? '0.9' : '0.45' ?>"
                          font-weight="<?= $isCurrentMonth ? 'bold' : 'normal' ?>">
                        <?= $monthLabel ?>
                    </text>
                    <?php if ($idx === 0 || date('Y', strtotime($enrolmentMonths[$idx] . '-01')) !== date('Y', strtotime($enrolmentMonths[$idx - 1] . '-01'))) : ?>
                    <text x="<?= $x + $barW / 2 ?>" y="<?= $mT + $cH + 32 ?>"
                          text-anchor="middle" fill="currentColor" font-size="11" opacity="0.35">
                        <?= date('Y', strtotime($enrolmentMonths[$idx] . '-01')) ?>
                    </text>
                    <?php endif; ?>
                <?php endforeach; ?>
            </svg>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 5: Topics ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Topics</p>
            <p class="slide-subtitle">What we teach</p>
        </div>
        <div class="word-cloud reveal reveal-delay-1">
            <?php
            $maxCount = max(array_column($topicsList, 'course_count'));
            $minSize = 1;    // rem
            $maxSize = 3.2;  // rem
            // Shuffle for a more organic cloud feel, but seed for consistency per load
            $shuffled = $topicsList;
            shuffle($shuffled);
            foreach ($shuffled as $topic) :
                $ratio = $maxCount > 0 ? $topic['course_count'] / $maxCount : 0;
                $size = round($minSize + ($maxSize - $minSize) * $ratio, 2);
                $countSize = round($size * 0.55, 2);
                ?>
            <a href="<?= $base ?>/courses.php?status[]=Active&amp;topics[]=<?= urlencode($topic['name']) ?>" class="word-cloud-item">
                <span class="word-cloud-label" style="font-size: <?= $size ?>rem;"><?= htmlspecialchars($topic['name']) ?></span>
                <span class="word-cloud-count" style="font-size: <?= $countSize ?>rem;"><?= $topic['course_count'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 6: Delivery Methods ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Delivery</p>
            <p class="slide-subtitle">How we teach</p>
        </div>
        <div class="word-cloud reveal reveal-delay-1">
            <?php
            $maxDM = max(array_column($deliveryMethodsList, 'course_count'));
            $shuffledDM = $deliveryMethodsList;
            shuffle($shuffledDM);
            foreach ($shuffledDM as $dm) :
                $ratio = $maxDM > 0 ? $dm['course_count'] / $maxDM : 0;
                $size = round(1.2 + 2.5 * $ratio, 2);
                $countSize = round($size * 0.55, 2);
                ?>
            <a href="<?= $base ?>/courses.php?status[]=Active&amp;delivery[]=<?= urlencode($dm['name']) ?>" class="word-cloud-item">
                <span class="word-cloud-label" style="font-size: <?= $size ?>rem;"><?= htmlspecialchars($dm['name']) ?></span>
                <span class="word-cloud-count" style="font-size: <?= $countSize ?>rem;"><?= $dm['course_count'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 7: Audiences ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Audiences</p>
            <p class="slide-subtitle">Who we teach</p>
        </div>
        <div class="word-cloud reveal reveal-delay-1">
            <?php
            $maxAud = max(array_column($audiencesList, 'course_count'));
            $shuffledAud = $audiencesList;
            shuffle($shuffledAud);
            foreach ($shuffledAud as $audience) :
                $ratio = $maxAud > 0 ? $audience['course_count'] / $maxAud : 0;
                $size = round(1.2 + 2.5 * $ratio, 2);
                $countSize = round($size * 0.55, 2);
                ?>
            <a href="<?= $base ?>/courses.php?status[]=Active&amp;audiences[]=<?= urlencode($audience['name']) ?>" class="word-cloud-item">
                <span class="word-cloud-label" style="font-size: <?= $size ?>rem;"><?= htmlspecialchars($audience['name']) ?></span>
                <span class="word-cloud-count" style="font-size: <?= $countSize ?>rem;"><?= $audience['course_count'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 8: Partners ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Partners</p>
            <p class="slide-subtitle"><?= count($partnersList) ?> learning partners</p>
        </div>
        <div class="word-cloud reveal reveal-delay-1">
            <?php
            $maxPartner = max(array_column($partnersList, 'course_count'));
            $shuffledPartners = $partnersList;
            shuffle($shuffledPartners);
            foreach ($shuffledPartners as $partner) :
                $ratio = $maxPartner > 0 ? $partner['course_count'] / $maxPartner : 0;
                $size = round(1 + 2.2 * $ratio, 2);
                $countSize = round($size * 0.55, 2);
                ?>
            <a href="<?= $base ?>/courses.php?status[]=Active&amp;partners[]=<?= (int)$partner['id'] ?>" class="word-cloud-item">
                <span class="word-cloud-label" style="font-size: <?= $size ?>rem;"><?= htmlspecialchars($partner['name']) ?></span>
                <?php if ($partner['course_count'] > 0) : ?>
                <span class="word-cloud-count" style="font-size: <?= $countSize ?>rem;"><?= $partner['course_count'] ?></span>
                <?php endif; ?>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 9: Platforms ===== -->
<section class="slide">
    <div class="slide-inner">
        <div class="text-center mb-5 reveal">
            <p class="slide-title">Platforms</p>
            <p class="slide-subtitle"><?= count($platformsList) ?> learning platforms</p>
        </div>
        <div class="word-cloud reveal reveal-delay-1">
            <?php
            $maxPlatform = max(array_column($platformsList, 'course_count'));
            $shuffledPlatforms = $platformsList;
            shuffle($shuffledPlatforms);
            foreach ($shuffledPlatforms as $platform) :
                $ratio = $maxPlatform > 0 ? $platform['course_count'] / $maxPlatform : 0;
                $size = round(1 + 2.2 * $ratio, 2);
                $countSize = round($size * 0.55, 2);
                ?>
            <a href="<?= $base ?>/courses.php?status[]=Active&amp;platforms[]=<?= urlencode($platform['name']) ?>" class="word-cloud-item">
                <span class="word-cloud-label" style="font-size: <?= $size ?>rem;"><?= htmlspecialchars($platform['name']) ?></span>
                <span class="word-cloud-count" style="font-size: <?= $countSize ?>rem;"><?= $platform['course_count'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ===== SLIDE 10: Fin ===== -->
<section class="slide">
    <div class="slide-inner text-center">
        <div class="reveal">
            <p class="hero-title" style="font-size: clamp(2rem, 5vw, 3.5rem);">Thank you</p>
        </div>
        <div class="reveal reveal-delay-2">
            <p class="hero-subtitle">
                <a href="<?= $base ?>/" style="color: var(--accent); text-decoration: none;">Back to Dashboard <i class="bi bi-arrow-right"></i></a>
            </p>
        </div>
    </div>
</section>

<!--
    JavaScript: IntersectionObserver for scroll-triggered reveal animations.
    This is the only way to reliably detect when elements scroll into the viewport
    across all browsers. CSS scroll-driven animations (animation-timeline: view())
    are not yet supported in Firefox or Safari. Without this script, the page still
    renders all content — it just won't animate in.
-->
<script>
if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    document.querySelectorAll('.reveal').forEach(function(el) {
        el.classList.add('visible');
    });
} else {
    var observer = new IntersectionObserver(function(entries) {
        entries.forEach(function(entry) {
            if (entry.isIntersecting) {
                entry.target.classList.add('visible');
            }
        });
    }, { threshold: 0.15 });

    document.querySelectorAll('.reveal').forEach(function(el) {
        observer.observe(el);
    });
}
</script>
</body>
</html>
