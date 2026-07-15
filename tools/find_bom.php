<?php

/**
 * Find the file emitting a UTF-8 BOM before the application's own output.
 *
 * PHP emits everything outside <?php verbatim, so a BOM in an INCLUDED file
 * prepends EF BB BF to every response the app produces. That corrupts binary
 * output (images served through a PHP endpoint arrive with three junk bytes on
 * the front and fail to decode) and breaks header() with "headers already
 * sent". It is invisible in a browser and in most editors.
 *
 * Notepad is the usual source: its "UTF-8" has historically meant "UTF-8 WITH
 * BOM", so editing a file on the box — or re-saving one to "fix" it — adds one.
 *
 * A filesystem scan for *.php can miss the culprit: config.php honours
 * LSAPP_INCLUDES_DIR, so includes may load from outside the web root. This asks
 * PHP what it ACTUALLY loaded instead, which cannot be fooled.
 *
 * Writes nothing.
 *
 * Usage:
 *   php tools/find_bom.php
 *
 * Exit 0 = clean, 2 = BOM found, 1 = could not run.
 */

// Capture anything the bootstrap emits — that IS the symptom, not a proxy for it.
ob_start();
require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/config.php';
$leaked = ob_get_clean();

echo "BOM Hunt\n";
echo str_repeat('=', 72) . "\n\n";

echo "Bytes emitted by the bootstrap before any app output:\n";
if ($leaked === '') {
    echo "  none — nothing is leaking. If a response still shows a BOM, the\n";
    echo "  emitting file is loaded by that page and not by config.php.\n\n";
} else {
    echo "  " . strlen($leaked) . " byte(s): " . trim(chunk_split(strtoupper(bin2hex($leaked)), 2, ' ')) . "\n";
    $boms = substr_count($leaked, "\xEF\xBB\xBF");
    echo "  that is " . ($boms > 0 ? "$boms BOM(s)" : "NOT a BOM — something is echoing") . "\n\n";
}

echo "Every file PHP actually loaded, checked byte-for-byte:\n";
echo str_repeat('-', 72) . "\n";

$found = [];
foreach (get_included_files() as $file) {
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        continue;
    }
    $head = fread($fh, 3);
    fclose($fh);

    if ($head === "\xEF\xBB\xBF") {
        $found[] = $file;
        echo "  BOM -> $file\n";
    }
}

if (!$found) {
    echo "  none of the " . count(get_included_files()) . " loaded files starts with a BOM.\n";
}

echo str_repeat('-', 72) . "\n\n";

if (!$found && $leaked === '') {
    echo "VERDICT: CLEAN.\n";
    exit(0);
}

if ($found) {
    echo "VERDICT: " . count($found) . " file(s) carry a BOM.\n\n";
    echo "Strip each with (back it up first):\n\n";
    foreach ($found as $f) {
        echo "  \$p = '" . str_replace("'", "''", $f) . "'\n";
    }
    echo "\n";
    echo "  Copy-Item \$p \"\$p.bak-\$(Get-Date -Format yyyyMMdd-HHmmss)\"\n";
    echo "  \$b = [System.IO.File]::ReadAllBytes(\$p)\n";
    echo "  \$i = 0\n";
    echo "  while (\$b.Length -ge \$i+3 -and \$b[\$i] -eq 0xEF -and \$b[\$i+1] -eq 0xBB -and \$b[\$i+2] -eq 0xBF) { \$i += 3 }\n";
    echo "  if (\$i -gt 0 -and \$i -lt \$b.Length) { [System.IO.File]::WriteAllBytes(\$p, \$b[\$i..(\$b.Length-1)]); \"stripped \$(\$i/3)\" }\n\n";
    echo "Do NOT re-save in Notepad — its \"UTF-8\" writes the BOM back.\n";
    exit(2);
}

echo "VERDICT: bytes are leaking but no loaded file starts with a BOM.\n";
echo "A BOM may sit mid-file (after a closing ?>), or something is echoing.\n";
exit(2);
