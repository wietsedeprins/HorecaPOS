<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Minimale PHP-template-renderer. Templates staan in app/Views en gebruiken $e() voor escaping.
 */
final class View
{
    public function __construct(private string $directory)
    {
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/main'): string
    {
        $content = $this->renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }

        return $this->renderFile($layout, $data + ['content' => $content]);
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string, mixed> $data */
    private function renderFile(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#i', $template) || str_contains($template, '..')) {
            throw new RuntimeException('Ongeldige templatenaam.');
        }
        $file = $this->directory . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('Template niet gevonden: ' . $template);
        }

        $e = [self::class, 'escape'];

        return (static function (string $__file, array $__data, callable $e): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
            } catch (\Throwable $ex) {
                ob_end_clean();
                throw $ex;
            }

            return (string) ob_get_clean();
        })($file, $data, $e);
    }
}
