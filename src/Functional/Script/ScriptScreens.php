<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Mapin\Functional\Surface\HtmlNode;

/**
 * Draws what the scripts of a screen render into it, so the screen reader sees one page.
 *
 * A view hands part of the screen (often all of it) to a React entry point: the view, a view it
 * includes or its layout names the script (`@vite('resources/js/app.jsx')`), the script mounts a
 * component on an element (`createRoot(document.getElementById('cart')).render(<Pos />)`), and the
 * element is in the view. Each mount whose element is in the screen's markup is drawn under that
 * element (JsxTree); a mount whose element is not there belongs to another screen and is left
 * alone, which is how a layout's entry with a mount per screen is read correctly on each one.
 *
 * What the drawn buttons do is answered after the screen is read, with resolve(): the requests
 * their handlers make, from the requests the JavaScript extractor already read (ScriptHandlers).
 */
final class ScriptScreens
{
    /** A script the reader follows: JavaScript and JSX. TypeScript and Vue are named as limits. */
    private const READ = ['js', 'jsx', 'mjs'];

    private const NAMED_ONLY = ['ts', 'tsx', 'vue'];

    private ?JsxTree $tree = null;

    private readonly ScriptHandlers $handlers;

    public function __construct(
        private readonly ScriptModules $modules,
        ScriptRequests $requests,
        private readonly int $maxDepth = 16,
        int $handlerDepth = 4,
    ) {
        $this->handlers = new ScriptHandlers($modules, $requests, $handlerDepth);
    }

    /**
     * Draws the mounts of every entry the sources name under the elements of `$root` they mount
     * on. Returns what could not be read and the entries that were.
     *
     * @param  string[]  $sources  the view's own source, its masked text (includes inlined) and its layouts' sources
     * @return array{entries: string[], named: string[], drawn: int, limits: array<int, array{kind: string, detail: string}>} `named`: the entries read or named as a limit, and every module something was drawn from
     */
    public function graft(HtmlNode $root, array $sources): array
    {
        $this->tree = new JsxTree($this->modules, $this->maxDepth);
        $limits = [];
        $entries = [];
        $named = [];
        $drawn = 0;
        $byId = null;
        foreach ($this->entriesOf($sources) as $entry => $extension) {
            if (in_array($extension, self::NAMED_ONLY, true)) {
                $limits[] = ['kind' => 'script', 'detail' => "the view loads {$entry}: TypeScript and Vue screens are not read"];
                $named[] = $entry;

                continue;
            }
            $module = $this->modules->get($entry);
            if ($module === null) {
                $limits[] = ['kind' => 'script', 'detail' => "the view loads {$entry}: ".($this->modules->error($entry) ?? 'it could not be read')];
                $named[] = $entry;

                continue;
            }
            $found = ScriptMounts::find($module);
            if ($found['mounts'] === []) {
                continue;
            }
            $byId ??= $this->elementsById($root);
            foreach ($found['mounts'] as $mount) {
                $host = $byId[$mount['element']] ?? null;
                if ($host === null) {
                    continue;
                }
                $this->tree->mount($module, $mount['component'], $mount['props'], $mount['condition'], $host);
                $drawn++;
                $entries[$entry] = true;
            }
            if ($found['unread'] > 0 && isset($entries[$entry])) {
                $limits[] = ['kind' => 'script', 'detail' => "{$entry}: {$found['unread']} render call(s) whose element or component is not written in the code"];
            }
        }

        return ['entries' => array_keys($entries), 'named' => array_values(array_unique([...array_keys($entries), ...$named, ...$this->tree->drawnModules()])), 'drawn' => $drawn, 'limits' => [...$limits, ...$this->tree->limits()]];
    }

    /** @return array<string, int> components of a package drawn as a tag, by name */
    public function packageComponents(): array
    {
        return $this->tree?->packageComponents() ?? [];
    }

    /**
     * What a drawn control's handlers reach, by the handler ids the extractor read off it.
     *
     * @return array<string,mixed>|null null when the ids are not this screen's
     */
    public function resolve(string $handlerIds): ?array
    {
        if ($this->tree === null) {
            return null;
        }
        $handlers = [];
        foreach (preg_split('/\s+/', trim($handlerIds)) ?: [] as $id) {
            if (isset($this->tree->handlers[(int) $id])) {
                $handlers[] = $this->tree->handlers[(int) $id];
            }
        }

        return $handlers !== [] ? $this->handlers->resolveAll($handlers) : null;
    }

    /**
     * The scripts the sources name, as project paths that exist: `resources/js/app.jsx` in
     * `@vite([...])`, a helper call or a plain attribute.
     *
     * @param  string[]  $sources
     * @return array<string, string> path => extension, in the order they appear
     */
    private function entriesOf(array $sources): array
    {
        $out = [];
        foreach ($sources as $source) {
            if (preg_match_all('#[\w./\-]+\.('.implode('|', [...self::READ, ...self::NAMED_ONLY]).')\b#', self::withoutComments($source), $m, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($m as [$path, $extension]) {
                $path = ltrim((string) preg_replace('#^(\./|/)+#', '', $path), '/');
                // A Vite entry is project-relative; a bare name only counts when it is a file.
                if (! isset($out[$path]) && $this->modules->exists($path)) {
                    $out[$path] = $extension;
                }
            }
        }

        return $out;
    }

    /**
     * A view's source without its comments (`{{-- drawn by OrderList.jsx --}}`, `<!-- -->`, and a
     * script's block and line comments): a script a comment names is no script the view loads.
     */
    public static function withoutComments(string $source): string
    {
        return (string) preg_replace(['/\{\{--.*?--\}\}/s', '/<!--.*?-->/s', '#/\*.*?\*/#s', '#(?<![:\'"\w\\\\/])//[^\n]*#'], ' ', $source);
    }

    /** @return array<string, HtmlNode> the first element with each id */
    private function elementsById(HtmlNode $root): array
    {
        $out = [];
        foreach ($root->descendants() as $el) {
            $id = $el->attr('id');
            if ($id !== null && $id !== '' && ! isset($out[$id])) {
                $out[$id] = $el;
            }
        }

        return $out;
    }
}
