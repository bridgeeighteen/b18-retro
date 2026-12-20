<?php

declare(strict_types=1);

namespace B18Retro\Service;

use Parsedown;

/**
 * Parsedown Safe Mode. Raw HTML is escaped and unsafe URL schemes are sanitized.
 */
final class MarkdownPreparser
{
    private Parsedown $parsedown;

    public function __construct()
    {
        $this->parsedown = new Parsedown();
        $this->parsedown->setSafeMode(true);
    }

    public function toHtml(string $markdown): string
    {
        return $this->parsedown->text($markdown);
    }

    /**
     * Plain-text rendering for legacy `format=text` clients.
     */
    public function toText(string $markdown): string
    {
        $html = $this->toHtml($markdown);
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(?:p|div|li|h[1-6]|tr|blockquote)>#i', "\n", $html) ?? $html;
        $html = preg_replace('#<li\b[^>]*>#i', '- ', $html) ?? $html;
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
