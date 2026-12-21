<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

/**
 * Helppagina's (Sprint 11, P2): korte artikels uit resources/help/NN-slug.md, met dezelfde
 * veilige Markdown-weergave als de juridische teksten. Zoeken gebeurt in de browser.
 */
final class HelpController
{
    public function __construct(private View $view, private Config $config)
    {
    }

    /** @return list<array{slug: string, title: string, summary: string, text: string, file: string}> */
    public static function articles(string $root): array
    {
        $out = [];
        foreach (glob($root . '/resources/help/[0-9][0-9]-*.md') ?: [] as $file) {
            $md = (string) file_get_contents($file);
            preg_match('/^#\s+(.+)$/m', $md, $t);
            $body = trim((string) preg_replace('/^#\s+.+$/m', '', $md, 1));
            $blocks = array_values(array_filter(array_map('trim', preg_split('/(?:\r\n|\r|\n)[ \t]*(?:\r\n|\r|\n)/', $body) ?: []), static fn (string $b): bool => $b !== '' && !str_starts_with($b, '#')));
            $first = (string) preg_replace('/^\s*(-|\*|\d+\.)\s+/m', '', $blocks[0] ?? '');
            $first = (string) preg_replace('/\s+/', ' ', $first);
            // Zoektekst: zonder opmaak, maar met koppeltekens in woorden (bv. "print-bridge").
            $plain = trim((string) preg_replace(['/^!\[([^\]]*)\]\([^)]*\)$/m', '/^\s*(#+|[-*]|\d+\.)\s+/m', '/[#*`|>]+/'], ['$1', ' ', ' '], $md));
            $out[] = ['slug' => (string) preg_replace('/^\d\d-|\.md$/', '', basename($file)), 'title' => trim($t[1] ?? basename($file)),
                'summary' => (string) preg_replace(['/\*\*(.+?)\*\*/', LegalText::EMPHASIS], '$1', $first), 'text' => mb_strtolower((string) preg_replace('/\s+/', ' ', $plain)), 'file' => $file];
        }

        return $out;
    }

    public function index(Request $request): Response
    {
        return $this->page('pages/help', ['articles' => self::articles($this->root()), 'pageTitle' => 'Hulp']);
    }

    public function show(Request $request, string $slug): Response
    {
        $articles = self::articles($this->root());
        foreach ($articles as $i => $a) {
            if ($a['slug'] === $slug) {
                return $this->page('pages/help-artikel', [
                    'article' => $a, 'html' => LegalText::toHtml((string) file_get_contents($a['file']), $this->basePath() . '/assets/help/'),
                    'prev' => $articles[$i - 1] ?? null, 'next' => $articles[$i + 1] ?? null, 'pageTitle' => $a['title'],
                ]);
            }
        }
        throw HttpException::notFound();
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data): Response
    {
        $response = Response::html($this->view->render($template, $data + [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => $this->basePath(),
            'scripts' => $template === 'pages/help' ? ['help.js'] : [],
            'robots' => (bool) $this->config->get('saas.site_public', false) ? 'index, follow' : 'noindex, nofollow',
        ]));
        $response->setHeader('Cache-Control', 'no-cache');

        return $response;
    }

    private function basePath(): string
    {
        return rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/');
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
