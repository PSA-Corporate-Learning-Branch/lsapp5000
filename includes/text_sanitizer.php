<?php

/**
 * Text Sanitizer — normalizes Word/Outlook paste artifacts.
 *
 * Call sanitizeText() on any user-supplied text before storing to the database.
 * Handles smart quotes, em/en dashes, non-breaking spaces, zero-width characters,
 * and other common paste problems from Microsoft Word and Outlook.
 *
 * Usage:
 *   $clean = sanitizeText(trim($_POST['description']));
 */

/**
 * Normalize common Word/Outlook paste artifacts in text.
 *
 * @param string|null $text Raw input text
 * @return string Cleaned text (or empty string if null)
 */
function sanitizeText(?string $text): string
{
    if ($text === null || $text === '') {
        return '';
    }

    // Smart quotes → straight quotes
    $text = strtr($text, [
        "\u{201C}" => '"',  // left double quotation mark
        "\u{201D}" => '"',  // right double quotation mark
        "\u{201E}" => '"',  // double low-9 quotation mark
        "\u{201F}" => '"',  // double high-reversed-9 quotation mark
        "\u{2018}" => "'",  // left single quotation mark
        "\u{2019}" => "'",  // right single quotation mark (and apostrophe)
        "\u{201A}" => "'",  // single low-9 quotation mark
        "\u{201B}" => "'",  // single high-reversed-9 quotation mark
        "\u{00AB}" => '"',  // left-pointing double angle quotation mark
        "\u{00BB}" => '"',  // right-pointing double angle quotation mark
        "\u{2039}" => "'",  // single left-pointing angle quotation mark
        "\u{203A}" => "'",  // single right-pointing angle quotation mark
    ]);

    // Dashes → standard hyphen or double-hyphen
    $text = strtr($text, [
        "\u{2014}" => '--', // em dash → double hyphen (preserves intent)
        "\u{2015}" => '--', // horizontal bar
        "\u{2013}" => '-',  // en dash
        "\u{2012}" => '-',  // figure dash
    ]);

    // Other typography
    $text = strtr($text, [
        "\u{2026}" => '...', // horizontal ellipsis
        "\u{2022}" => '-',   // bullet
        "\u{2023}" => '-',   // triangular bullet
        "\u{2043}" => '-',   // hyphen bullet
        "\u{25E6}" => '-',   // white bullet
        "\u{2219}" => '-',   // bullet operator
    ]);

    // Whitespace normalization
    $text = strtr($text, [
        "\u{00A0}" => ' ',  // non-breaking space
        "\u{202F}" => ' ',  // narrow no-break space
        "\u{2007}" => ' ',  // figure space
        "\u{2008}" => ' ',  // punctuation space
        "\u{2009}" => ' ',  // thin space
        "\u{200A}" => ' ',  // hair space
        "\u{205F}" => ' ',  // medium mathematical space
        "\u{3000}" => ' ',  // ideographic space
        "\t"       => '    ', // tab → 4 spaces (consistent rendering)
    ]);

    // Remove invisible/zero-width characters
    $text = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{FEFF}\x{00AD}\x{2060}\x{180E}]/u', '', $text);

    // Normalize line endings
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    // Collapse 3+ consecutive blank lines to 2 (preserve paragraph breaks)
    $text = preg_replace('/\n{3,}/', "\n\n", $text);

    // Remove trailing whitespace from each line
    $text = preg_replace('/[ \t]+$/m', '', $text);

    return trim($text);
}
