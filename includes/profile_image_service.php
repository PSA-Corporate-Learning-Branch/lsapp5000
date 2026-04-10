<?php

/**
 * Profile Image Service
 *
 * Handles profile photo upload validation, EXIF rotation, cropping,
 * resizing, and file management.
 */

/**
 * Remove a profile photo from disk.
 */
function removeProfilePhoto(string $profileImageDir, ?string $filename): void
{
    if ($filename) {
        // basename() prevents path traversal from corrupted DB values
        $path = $profileImageDir . basename($filename);
        if (is_file($path)) {
            unlink($path); // nosemgrep: php.lang.security.unlink-use.unlink-use
        }
    }
}

/**
 * Process a profile photo upload: validate, EXIF-rotate, crop, resize to 420x420.
 *
 * @param string $idir       Person IDIR (used for filename)
 * @param array  $file       The $_FILES['profile_photo'] entry
 * @param array  $cropCoords ['x' => int, 'y' => int, 'w' => int, 'h' => int]
 * @param string $profileImageDir  Full path to profile images directory
 * @param string|null $oldImage    Existing filename to delete on success
 * @return array{filename: string|null, error: string|null}
 */
function processProfilePhotoUpload(
    string $idir,
    array $file,
    array $cropCoords,
    string $profileImageDir,
    ?string $oldImage
): array {
    // Validate size (5 MB)
    if ($file['size'] > 5 * 1024 * 1024) {
        return ['filename' => null, 'error' => 'Photo must be under 5 MB.'];
    }

    // Validate MIME type via finfo
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        return ['filename' => null, 'error' => 'Photo must be a JPEG, PNG, or WebP image.'];
    }

    $dimError = validateProfilePhotoDimensions(@getimagesize($file['tmp_name']));
    if ($dimError) {
        return ['filename' => null, 'error' => $dimError];
    }

    // Load source image
    $srcImage = match ($mime) {
        'image/jpeg' => imagecreatefromjpeg($file['tmp_name']),
        'image/png' => imagecreatefrompng($file['tmp_name']),
        'image/webp' => imagecreatefromwebp($file['tmp_name']),
        default => false,
    };
    if (!$srcImage) {
        return ['filename' => null, 'error' => 'Could not read image file.'];
    }

    // Handle EXIF rotation for JPEG
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file['tmp_name']);
        if ($exif && isset($exif['Orientation'])) {
            $srcImage = match ((int)$exif['Orientation']) {
                3 => imagerotate($srcImage, 180, 0),
                6 => imagerotate($srcImage, -90, 0),
                8 => imagerotate($srcImage, 90, 0),
                default => $srcImage,
            };
        }
    }

    $srcW = imagesx($srcImage);
    $srcH = imagesy($srcImage);

    // Apply crop coordinates
    $cropX = max(0, $cropCoords['x']);
    $cropY = max(0, $cropCoords['y']);
    $cropW = $cropCoords['w'];
    $cropH = $cropCoords['h'];

    // Fallback: center-crop the largest square if no valid crop
    if ($cropW <= 0 || $cropH <= 0) {
        $side = min($srcW, $srcH);
        $cropX = (int)(($srcW - $side) / 2);
        $cropY = (int)(($srcH - $side) / 2);
        $cropW = $side;
        $cropH = $side;
    }

    // Clamp crop to source bounds
    $cropX = min($cropX, $srcW - 1);
    $cropY = min($cropY, $srcH - 1);
    $cropW = min($cropW, $srcW - $cropX);
    $cropH = min($cropH, $srcH - $cropY);

    // Resize to 420x420
    $dest = imagecreatetruecolor(420, 420);
    imagecopyresampled($dest, $srcImage, 0, 0, $cropX, $cropY, 420, 420, $cropW, $cropH);

    // Save as JPEG
    $filename = strtoupper($idir) . '_' . bin2hex(random_bytes(8)) . '.jpg';
    ensureDirectoryExists($profileImageDir);
    imagejpeg($dest, $profileImageDir . $filename, 85);

    imagedestroy($srcImage);
    imagedestroy($dest);

    // Delete old photo
    removeProfilePhoto($profileImageDir, $oldImage);

    return ['filename' => $filename, 'error' => null];
}
