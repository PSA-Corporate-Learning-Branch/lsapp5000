<?php
require_once 'db_connection.php';

$courseId = $_GET['id'] ?? 0;
$message = '';
$messageType = '';

if (!$courseId) {
    header('Location: courses.php');
    exit;
}

// Handle form submission
if ($_POST) {
    try {
        $db->beginTransaction();
        
        $updateQuery = "
            UPDATE courses SET
                CourseName = :courseName,
                CourseShort = :courseShort,
                ItemCode = :itemCode,
                Status = :status,
                ClassTimes = :classTimes,
                ClassDays = :classDays,
                ELM = :elm,
                PreWork = :preWork,
                PostWork = :postWork,
                CourseOwner = :courseOwner,
                MinMax = :minMax,
                CourseNotes = :courseNotes,
                Requested = :requested,
                RequestedBy = :requestedBy,
                EffectiveDate = :effectiveDate,
                CourseDescription = :courseDescription,
                CourseAbstract = :courseAbstract,
                Prerequisites = :prerequisites,
                Keywords = :keywords,
                Category = :category,
                Method = :method,
                elearning = :elearning,
                WeShip = :weShip,
                ProjectNumber = :projectNumber,
                Responsibility = :responsibility,
                ServiceLine = :serviceLine,
                STOB = :stob,
                MinEnroll = :minEnroll,
                MaxEnroll = :maxEnroll,
                StartTime = :startTime,
                EndTime = :endTime,
                Color = :color,
                Featured = :featured,
                Developer = :developer,
                EvaluationsLink = :evaluationsLink,
                LearningHubPartner = :learningHubPartner,
                Alchemer = :alchemer,
                Topics = :topics,
                Audience = :audience,
                Levels = :levels,
                Reporting = :reporting,
                PathLAN = :pathLAN,
                PathStaging = :pathStaging,
                PathLive = :pathLive,
                PathNIK = :pathNIK,
                PathTeams = :pathTeams,
                isMoodle = :isMoodle,
                TaxProcessed = :taxProcessed,
                TaxProcessedBy = :taxProcessedBy,
                ELMCourseID = :elmCourseID,
                Modified = datetime('now'),
                Platform = :platform,
                HUBInclude = :hubInclude,
                RegistrationLink = :registrationLink,
                CourseNameSlug = :courseNameSlug,
                HubExpirationDate = :hubExpirationDate,
                OpenAccessOptin = :openAccessOptin,
                HubIncludeSync = :hubIncludeSync,
                HubIncludePersist = :hubIncludePersist,
                HubPersistMessage = :hubPersistMessage,
                HubIncludePersistState = :hubIncludePersistState
            WHERE CourseID = :courseId
        ";
        
        $stmt = $db->prepare($updateQuery);
        $stmt->execute([
            ':courseName' => $_POST['courseName'],
            ':courseShort' => $_POST['courseShort'],
            ':itemCode' => $_POST['itemCode'],
            ':status' => $_POST['status'],
            ':classTimes' => $_POST['classTimes'],
            ':classDays' => $_POST['classDays'],
            ':elm' => $_POST['elm'],
            ':preWork' => $_POST['preWork'],
            ':postWork' => $_POST['postWork'],
            ':courseOwner' => $_POST['courseOwner'],
            ':minMax' => $_POST['minMax'],
            ':courseNotes' => $_POST['courseNotes'],
            ':requested' => $_POST['requested'],
            ':requestedBy' => $_POST['requestedBy'],
            ':effectiveDate' => $_POST['effectiveDate'],
            ':courseDescription' => $_POST['courseDescription'],
            ':courseAbstract' => $_POST['courseAbstract'],
            ':prerequisites' => $_POST['prerequisites'],
            ':keywords' => $_POST['keywords'],
            ':category' => $_POST['category'],
            ':method' => $_POST['method'],
            ':elearning' => $_POST['elearning'],
            ':weShip' => $_POST['weShip'],
            ':projectNumber' => $_POST['projectNumber'],
            ':responsibility' => $_POST['responsibility'],
            ':serviceLine' => $_POST['serviceLine'],
            ':stob' => $_POST['stob'],
            ':minEnroll' => $_POST['minEnroll'] ?: null,
            ':maxEnroll' => $_POST['maxEnroll'] ?: null,
            ':startTime' => $_POST['startTime'],
            ':endTime' => $_POST['endTime'],
            ':color' => $_POST['color'],
            ':featured' => $_POST['featured'],
            ':developer' => $_POST['developer'],
            ':evaluationsLink' => $_POST['evaluationsLink'],
            ':learningHubPartner' => $_POST['learningHubPartner'],
            ':alchemer' => $_POST['alchemer'],
            ':topics' => $_POST['topics'],
            ':audience' => $_POST['audience'],
            ':levels' => $_POST['levels'],
            ':reporting' => $_POST['reporting'],
            ':pathLAN' => $_POST['pathLAN'],
            ':pathStaging' => $_POST['pathStaging'],
            ':pathLive' => $_POST['pathLive'],
            ':pathNIK' => $_POST['pathNIK'],
            ':pathTeams' => $_POST['pathTeams'],
            ':isMoodle' => $_POST['isMoodle'],
            ':taxProcessed' => $_POST['taxProcessed'],
            ':taxProcessedBy' => $_POST['taxProcessedBy'],
            ':elmCourseID' => $_POST['elmCourseID'],
            ':platform' => $_POST['platform'],
            ':hubInclude' => $_POST['hubInclude'],
            ':registrationLink' => $_POST['registrationLink'],
            ':courseNameSlug' => $_POST['courseNameSlug'],
            ':hubExpirationDate' => $_POST['hubExpirationDate'],
            ':openAccessOptin' => $_POST['openAccessOptin'],
            ':hubIncludeSync' => $_POST['hubIncludeSync'],
            ':hubIncludePersist' => $_POST['hubIncludePersist'],
            ':hubPersistMessage' => $_POST['hubPersistMessage'],
            ':hubIncludePersistState' => $_POST['hubIncludePersistState'],
            ':courseId' => $courseId
        ]);
        
        $db->commit();
        $message = 'Course updated successfully!';
        $messageType = 'success';
        
    } catch (Exception $e) {
        $db->rollBack();
        $message = 'Error updating course: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Get course details
$courseStmt = $db->prepare("SELECT * FROM courses WHERE CourseID = :id");
$courseStmt->execute([':id' => $courseId]);
$course = $courseStmt->fetch();

if (!$course) {
    header('Location: courses.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Course - <?= htmlspecialchars($course['CourseName']) ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="container">
        <div class="breadcrumb">
            <a href="courses.php">← Back to Course List</a> | 
            <a href="course_view.php?id=<?= $courseId ?>">View Course Details</a>
        </div>
        
        <h1>Edit Course</h1>
        
        <?php if ($message): ?>
            <div class="message <?= $messageType ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <form method="post" class="course-edit-form">
            <div class="form-section">
                <h2>Basic Information</h2>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="courseName">Course Name *</label>
                        <input type="text" id="courseName" name="courseName" 
                               value="<?= htmlspecialchars($course['CourseName'] ?? '') ?>" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="courseShort">Short Name</label>
                        <input type="text" id="courseShort" name="courseShort" 
                               value="<?= htmlspecialchars($course['CourseShort'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="itemCode">Item Code</label>
                        <input type="text" id="itemCode" name="itemCode" 
                               value="<?= htmlspecialchars($course['ItemCode'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="Active" <?= $course['Status'] === 'Active' ? 'selected' : '' ?>>Active</option>
                            <option value="Inactive" <?= $course['Status'] === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                            <option value="Draft" <?= $course['Status'] === 'Draft' ? 'selected' : '' ?>>Draft</option>
                            <option value="Retired" <?= $course['Status'] === 'Retired' ? 'selected' : '' ?>>Retired</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="courseDescription">Course Description</label>
                    <textarea id="courseDescription" name="courseDescription" rows="4"><?= htmlspecialchars($course['CourseDescription'] ?? '') ?></textarea>
                </div>
                
                <div class="form-group">
                    <label for="courseAbstract">Course Abstract</label>
                    <textarea id="courseAbstract" name="courseAbstract" rows="3"><?= htmlspecialchars($course['CourseAbstract'] ?? '') ?></textarea>
                </div>
            </div>
            
            <div class="form-section">
                <h2>Course Details</h2>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="category">Category</label>
                        <input type="text" id="category" name="category" 
                               value="<?= htmlspecialchars($course['Category'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="method">Method</label>
                        <input type="text" id="method" name="method" 
                               value="<?= htmlspecialchars($course['Method'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="topics">Topics</label>
                        <input type="text" id="topics" name="topics" 
                               value="<?= htmlspecialchars($course['Topics'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="audience">Audience</label>
                        <input type="text" id="audience" name="audience" 
                               value="<?= htmlspecialchars($course['Audience'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="platform">Platform</label>
                        <input type="text" id="platform" name="platform" 
                               value="<?= htmlspecialchars($course['Platform'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="learningHubPartner">Learning Hub Partner</label>
                        <input type="text" id="learningHubPartner" name="learningHubPartner" 
                               value="<?= htmlspecialchars($course['LearningHubPartner'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="prerequisites">Prerequisites</label>
                    <textarea id="prerequisites" name="prerequisites" rows="2"><?= htmlspecialchars($course['Prerequisites'] ?? '') ?></textarea>
                </div>
                
                <div class="form-group">
                    <label for="keywords">Keywords</label>
                    <input type="text" id="keywords" name="keywords" 
                           value="<?= htmlspecialchars($course['Keywords'] ?? '') ?>">
                </div>
            </div>
            
            <div class="form-section">
                <h2>Scheduling & Enrollment</h2>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="classDays">Class Days</label>
                        <input type="number" id="classDays" name="classDays" min="0" step="0.5"
                               value="<?= htmlspecialchars($course['ClassDays'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="classTimes">Class Times</label>
                        <input type="text" id="classTimes" name="classTimes" 
                               value="<?= htmlspecialchars($course['ClassTimes'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="startTime">Start Time</label>
                        <input type="time" id="startTime" name="startTime" 
                               value="<?= htmlspecialchars($course['StartTime'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="endTime">End Time</label>
                        <input type="time" id="endTime" name="endTime" 
                               value="<?= htmlspecialchars($course['EndTime'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="minEnroll">Minimum Enrollment</label>
                        <input type="number" id="minEnroll" name="minEnroll" min="0"
                               value="<?= htmlspecialchars($course['MinEnroll'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="maxEnroll">Maximum Enrollment</label>
                        <input type="number" id="maxEnroll" name="maxEnroll" min="0"
                               value="<?= htmlspecialchars($course['MaxEnroll'] ?? '') ?>">
                    </div>
                </div>
            </div>
            
            <div class="form-section">
                <h2>Learning Hub Settings</h2>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="hubInclude">Include in Learning Hub</label>
                        <select id="hubInclude" name="hubInclude">
                            <option value="">Not Set</option>
                            <option value="Yes" <?= $course['HUBInclude'] === 'Yes' ? 'selected' : '' ?>>Yes</option>
                            <option value="No" <?= $course['HUBInclude'] === 'No' ? 'selected' : '' ?>>No</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="featured">Featured Course</label>
                        <select id="featured" name="featured">
                            <option value="">Not Set</option>
                            <option value="Yes" <?= $course['Featured'] === 'Yes' ? 'selected' : '' ?>>Yes</option>
                            <option value="No" <?= $course['Featured'] === 'No' ? 'selected' : '' ?>>No</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="registrationLink">Registration Link</label>
                        <input type="url" id="registrationLink" name="registrationLink" 
                               value="<?= htmlspecialchars($course['RegistrationLink'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="courseNameSlug">Course Name Slug</label>
                        <input type="text" id="courseNameSlug" name="courseNameSlug" 
                               value="<?= htmlspecialchars($course['CourseNameSlug'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="hubExpirationDate">Hub Expiration Date</label>
                    <input type="date" id="hubExpirationDate" name="hubExpirationDate" 
                           value="<?= htmlspecialchars($course['HubExpirationDate'] ?? '') ?>">
                </div>
            </div>
            
            <div class="form-section">
                <h2>Additional Information</h2>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="courseOwner">Course Owner</label>
                        <input type="text" id="courseOwner" name="courseOwner" 
                               value="<?= htmlspecialchars($course['CourseOwner'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="developer">Developer</label>
                        <input type="text" id="developer" name="developer" 
                               value="<?= htmlspecialchars($course['Developer'] ?? '') ?>">
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="projectNumber">Project Number</label>
                        <input type="text" id="projectNumber" name="projectNumber" 
                               value="<?= htmlspecialchars($course['ProjectNumber'] ?? '') ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="color">Course Color</label>
                        <input type="color" id="color" name="color" 
                               value="<?= htmlspecialchars($course['Color'] ?? '#ffffff') ?>">
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="courseNotes">Course Notes</label>
                    <textarea id="courseNotes" name="courseNotes" rows="3"><?= htmlspecialchars($course['CourseNotes'] ?? '') ?></textarea>
                </div>
                
                <div class="form-group">
                    <label for="evaluationsLink">Evaluations Link</label>
                    <input type="url" id="evaluationsLink" name="evaluationsLink" 
                           value="<?= htmlspecialchars($course['EvaluationsLink'] ?? '') ?>">
                </div>
            </div>
            
            <!-- Hidden fields for less commonly edited fields -->
            <input type="hidden" name="elm" value="<?= htmlspecialchars($course['ELM'] ?? '') ?>">
            <input type="hidden" name="preWork" value="<?= htmlspecialchars($course['PreWork'] ?? '') ?>">
            <input type="hidden" name="postWork" value="<?= htmlspecialchars($course['PostWork'] ?? '') ?>">
            <input type="hidden" name="minMax" value="<?= htmlspecialchars($course['MinMax'] ?? '') ?>">
            <input type="hidden" name="requested" value="<?= htmlspecialchars($course['Requested'] ?? '') ?>">
            <input type="hidden" name="requestedBy" value="<?= htmlspecialchars($course['RequestedBy'] ?? '') ?>">
            <input type="hidden" name="effectiveDate" value="<?= htmlspecialchars($course['EffectiveDate'] ?? '') ?>">
            <input type="hidden" name="elearning" value="<?= htmlspecialchars($course['elearning'] ?? '') ?>">
            <input type="hidden" name="weShip" value="<?= htmlspecialchars($course['WeShip'] ?? '') ?>">
            <input type="hidden" name="responsibility" value="<?= htmlspecialchars($course['Responsibility'] ?? '') ?>">
            <input type="hidden" name="serviceLine" value="<?= htmlspecialchars($course['ServiceLine'] ?? '') ?>">
            <input type="hidden" name="stob" value="<?= htmlspecialchars($course['STOB'] ?? '') ?>">
            <input type="hidden" name="alchemer" value="<?= htmlspecialchars($course['Alchemer'] ?? '') ?>">
            <input type="hidden" name="levels" value="<?= htmlspecialchars($course['Levels'] ?? '') ?>">
            <input type="hidden" name="reporting" value="<?= htmlspecialchars($course['Reporting'] ?? '') ?>">
            <input type="hidden" name="pathLAN" value="<?= htmlspecialchars($course['PathLAN'] ?? '') ?>">
            <input type="hidden" name="pathStaging" value="<?= htmlspecialchars($course['PathStaging'] ?? '') ?>">
            <input type="hidden" name="pathLive" value="<?= htmlspecialchars($course['PathLive'] ?? '') ?>">
            <input type="hidden" name="pathNIK" value="<?= htmlspecialchars($course['PathNIK'] ?? '') ?>">
            <input type="hidden" name="pathTeams" value="<?= htmlspecialchars($course['PathTeams'] ?? '') ?>">
            <input type="hidden" name="isMoodle" value="<?= htmlspecialchars($course['isMoodle'] ?? '') ?>">
            <input type="hidden" name="taxProcessed" value="<?= htmlspecialchars($course['TaxProcessed'] ?? '') ?>">
            <input type="hidden" name="taxProcessedBy" value="<?= htmlspecialchars($course['TaxProcessedBy'] ?? '') ?>">
            <input type="hidden" name="elmCourseID" value="<?= htmlspecialchars($course['ELMCourseID'] ?? '') ?>">
            <input type="hidden" name="openAccessOptin" value="<?= htmlspecialchars($course['OpenAccessOptin'] ?? '') ?>">
            <input type="hidden" name="hubIncludeSync" value="<?= htmlspecialchars($course['HubIncludeSync'] ?? '') ?>">
            <input type="hidden" name="hubIncludePersist" value="<?= htmlspecialchars($course['HubIncludePersist'] ?? '') ?>">
            <input type="hidden" name="hubPersistMessage" value="<?= htmlspecialchars($course['HubPersistMessage'] ?? '') ?>">
            <input type="hidden" name="hubIncludePersistState" value="<?= htmlspecialchars($course['HubIncludePersistState'] ?? '') ?>">
            
            <div class="form-actions">
                <button type="submit" class="btn-primary">Update Course</button>
                <a href="course_view.php?id=<?= $courseId ?>" class="btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</body>
</html>