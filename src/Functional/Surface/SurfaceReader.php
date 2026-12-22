<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

use Mapin\Functional\Script\ScriptScreens;
use Mapin\Functional\Slug;
use Mapin\Functional\Translation\Translations;

/**
 * Reads what one screen shows its user: its fields, its actions and the forms that tie them
 * together, from the Blade source of its main view and of every view it includes.
 *
 * It is the whole pipeline of this part of the layer in one call: mask the Blade (BladeMasker),
 * read the markup (HtmlParser), draw what the screen's React scripts render into it
 * (ScriptScreens, when given), extract (SurfaceExtractor), then turn the marked texts into plain
 * text in the host's language (Text).
 */
final class SurfaceReader
{
    private readonly BladeMasker $masker;

    private readonly HtmlParser $parser;

    private readonly SurfaceExtractor $extractor;

    /**
     * @param  \Closure(string):?string  $loadView  the source of a view by its dotted name
     * @param  array<string,string>  $componentMap
     * @param  string[]  $helpAttributes
     */
    public function __construct(
        private readonly \Closure $loadView,
        private readonly ?Translations $translations,
        array $componentMap = [],
        array $helpAttributes = ['data-help', 'data-ayuda'],
        private readonly ?ScriptScreens $scripts = null,
    ) {
        $this->masker = new BladeMasker($loadView);
        $this->parser = new HtmlParser;
        $this->extractor = new SurfaceExtractor($this->masker, $componentMap, $helpAttributes);
    }

    /**
     * @param  string[]  $layoutSources  the sources of the layouts the view extends, where its scripts are often loaded
     * @return array{fields: array<int, array<string,mixed>>, actions: array<int, array<string,mixed>>, forms: array<int, array<string,mixed>>, limits: array<int, array{kind:string, detail:string}>, unknown_components: array<string,int>, missing_keys: string[], scripts: string[]}
     */
    public function read(string $viewName, array $layoutSources = []): array
    {
        $empty = ['fields' => [], 'actions' => [], 'forms' => [], 'limits' => [], 'unknown_components' => [], 'missing_keys' => [], 'scripts' => []];
        $source = ($this->loadView)($viewName);
        if ($source === null) {
            return [...$empty, 'limits' => [['kind' => 'view', 'detail' => "the view {$viewName} could not be read"]]];
        }
        if (strlen($source) > 1_500_000) {
            return [...$empty, 'limits' => [['kind' => 'view', 'detail' => "the view {$viewName} is too large to read"]]];
        }

        $masked = $this->masker->mask($viewName, $source);
        $tree = $this->parser->parse($masked, $viewName);
        $graft = $this->scripts?->graft($tree, [$source, $masked, ...$layoutSources]) ?? ['entries' => [], 'named' => [], 'drawn' => 0, 'limits' => []];
        $raw = $this->extractor->extract($tree);
        $raw['fields'] = self::drawnOnce($raw['fields'], ['view', 'line', 'type', 'name', 'label_raw']);
        $raw['actions'] = self::drawnOnce($raw['actions'], ['view', 'line', 'kind', 'label_raw']);
        foreach ($raw['actions'] as &$rawAction) {
            $rawAction['script'] = isset($rawAction['handler']) ? $this->scripts?->resolve((string) $rawAction['handler']) : null;
        }
        unset($rawAction);

        $missing = [];
        $fields = [];
        $used = [];
        foreach ($raw['fields'] as $field) {
            $fields[] = $this->field($field, $used, $missing);
        }
        $rawActions = $raw['actions'];
        usort($rawActions, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $actions = [];
        $usedActions = [];
        foreach (array_values($rawActions) as $i => $action) {
            $actions[] = $this->action([...$action, 'order' => $i], $usedActions, $missing);
        }

        $forms = array_map(static fn (array $f): array => [
            'index' => $f['index'],
            'id' => $f['id'],
            'method' => $f['method'],
            'target' => $f['target'],
            'fields' => $f['fields'],
        ], $raw['forms']);

        return [
            'fields' => $fields,
            'actions' => $actions,
            'forms' => $forms,
            'limits' => [...$this->withScriptDrawn($this->masker->notes(), $source, $graft['named']), ...$graft['limits']],
            'unknown_components' => $raw['unknown_components'],
            'missing_keys' => array_values(array_unique($missing)),
            'scripts' => $graft['entries'],
        ];
    }

    /**
     * The same JSX drawn in two places that never show together (the payment panel in a phone
     * sheet when `isMobile`, and on the page when `!(isMobile)`) is one control: shown under what
     * both places have in common, and doing what either does. Two places that can show at once,
     * like a modal component's close button in two modals, stay two controls, as a Blade include
     * used twice does. Only for what a script drew.
     *
     * @param  array<int, array<string,mixed>>  $items
     * @param  string[]  $identity  the keys that make two items the same source
     * @return array<int, array<string,mixed>>
     */
    private static function drawnOnce(array $items, array $identity): array
    {
        $out = [];
        $bySource = [];
        /** @var array<int, array<int, array<int, mixed>>> $members the conditions of every place merged into each kept item */
        $members = [];
        foreach ($items as $item) {
            if (! isset($item['conditions']) || preg_match('/\.(jsx?|mjs)$/', (string) $item['view']) !== 1) {
                $out[] = $item;

                continue;
            }
            $id = json_encode(array_map(static fn (string $k) => $item[$k] ?? null, $identity));
            $conditions = array_values((array) $item['conditions']);
            foreach ($bySource[$id] ?? [] as $at) {
                // One control only when this place can never show together with any place already
                // merged into it: `a ? X : b ? X : X` is one, `a ? X : Y` beside `b && X` is not.
                foreach ($members[$at] as $member) {
                    if (! self::exclusive($member, $conditions)) {
                        continue 2;
                    }
                }
                $members[$at][] = $conditions;
                $out[$at]['conditions'] = array_values(array_intersect((array) $out[$at]['conditions'], $conditions));
                if (isset($item['handler'])) {
                    $handlers = [...preg_split('/\s+/', (string) ($out[$at]['handler'] ?? '')) ?: [], ...preg_split('/\s+/', (string) $item['handler']) ?: []];
                    $out[$at]['handler'] = trim(implode(' ', array_unique($handlers)));
                }

                continue 2;
            }
            $members[count($out)] = [$conditions];
            $bySource[$id][] = count($out);
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Whether two places can never show at once: one needs a condition, or one of its `&&`
     * parts, the other needs the exact opposite of. Read as written, never evaluated. A condition
     * with a `||` outside parentheses needs none of its parts on its own, so it is not split.
     *
     * The conditions are compared as text: a name in one component and the same name in another
     * are taken for one (SPEC.md section 4.4.1).
     *
     * @param  array<int, mixed>  $a
     * @param  array<int, mixed>  $b
     */
    private static function exclusive(array $a, array $b): bool
    {
        $parts = static function (array $conditions): array {
            $out = [];
            foreach ($conditions as $c) {
                $out[] = trim((string) $c);
                foreach (self::andParts((string) $c) as $part) {
                    $out[] = trim($part);
                }
            }

            return array_values(array_unique($out));
        };
        $pa = $parts($a);
        $pb = $parts($b);
        foreach ($pa as $part) {
            $opposite = preg_match('/^[\w$.]+$/', $part) === 1 ? ['!('.$part.')', '!'.$part] : ['!('.$part.')'];
            if (array_intersect($opposite, $pb) !== []) {
                return true;
            }
        }
        foreach ($pb as $part) {
            $opposite = preg_match('/^[\w$.]+$/', $part) === 1 ? ['!('.$part.')', '!'.$part] : ['!('.$part.')'];
            if (array_intersect($opposite, $pa) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts of `a && b && c` that must all hold, split only outside parentheses and strings;
     * none when the condition has a `||` or `??` outside them.
     *
     * @return string[]
     */
    private static function andParts(string $condition): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $start = 0;
        $length = strlen($condition);
        for ($i = 0; $i < $length; $i++) {
            $ch = $condition[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
            } elseif ($depth === 0 && ($ch === '|' || $ch === '?') && ($condition[$i + 1] ?? '') === $ch) {
                return [];
            } elseif ($depth === 0 && $ch === '&' && ($condition[$i + 1] ?? '') === '&') {
                $parts[] = substr($condition, $start, $i - $start);
                $start = $i + 2;
                $i++;
            }
        }
        $parts[] = substr($condition, $start);

        return count($parts) > 1 ? $parts : [];
    }

    /**
     * A view that loads a JSX, TSX or Vue entry point hands part of the screen (often all of it) to
     * a script. One whose mounts were drawn into the screen was read; any other is not (SPEC.md
     * section 4.4), and is said in the limits so a screen with no fields is not mistaken for a
     * screen with none.
     *
     * @param  array<int, array{kind:string, detail:string}>  $limits
     * @param  string[]  $read  the entries the script reader drew or already named as a limit
     * @return array<int, array{kind:string, detail:string}>
     */
    private function withScriptDrawn(array $limits, string $source, array $read = []): array
    {
        // A name in a comment (`{{-- drawn by OrderList.jsx --}}`, `// as in OrderList.jsx`) is
        // no script the view loads.
        $code = ScriptScreens::withoutComments($source);
        if (preg_match_all('/[\w\/.\-]+\.(?:jsx|tsx|vue)\b/', $code, $m) > 0) {
            $entries = array_unique($m[0]);
            // `OrderList.jsx` in a comment and the full path in the code are one entry point.
            $entries = array_filter($entries, static fn (string $e): bool => count(array_filter($entries, static fn (string $o): bool => $o !== $e && str_ends_with($o, '/'.$e))) === 0);
            foreach ($entries as $entry) {
                if (array_filter($read, static fn (string $r): bool => $r === $entry || str_ends_with($r, '/'.$entry)) !== []) {
                    continue;
                }
                $limits[] = ['kind' => 'script', 'detail' => "the view loads {$entry}: what that script draws is not read"];
            }
        }

        return $limits;
    }

    /**
     * @param  array<string,mixed>  $f
     * @param  array<string,int>  $used
     * @param  string[]  $missing
     * @return array<string,mixed>
     */
    private function field(array $f, array &$used, array &$missing): array
    {
        $name = $this->plain($f['name'], $missing);
        $name = $name !== null ? (string) preg_replace('/\[\d+\]/', '[]', $name) : null;
        $ident = $name !== null ? (string) preg_replace('/\[\]$/', '', $name) : '';
        if ($ident === '' || $ident === '{}') {
            $ident = (string) ($f['id'] ?? '');
        }
        if ($ident === '') {
            $ident = 'unnamed-'.($f['order'] + 1);
        }
        $ident = $this->unique($ident, $used);

        $label = $this->text($f['label_raw'], $missing);
        $required = (bool) $f['required'];
        $requiredSource = $f['required_source'];
        $labelDynamic = false;
        if ($label !== null) {
            $label['text'] = $this->trimLabel($label['text'], $marker);
            if ($label['i18n'] !== null) {
                $label['i18n'] = $this->trimLabel($label['i18n']);
            }
            if ($marker && ! $required) {
                $required = true;
                $requiredSource = 'marker';
            }
            if (preg_match('/^\{[^}]*\}$/', $label['text']) === 1 || $label['text'] === '') {
                $label = null;
                $labelDynamic = true;
            }
        }
        $candidate = $this->text($f['label_candidate_raw'], $missing);
        $placeholder = $this->text($f['placeholder_raw'], $missing);
        $help = $this->text($f['help_raw'], $missing);

        $options = [];
        foreach ($f['options'] as $o) {
            $text = $this->text($o['label_raw'], $missing);
            $options[] = array_filter([
                'value' => $this->plain($o['value'], $missing) ?? '',
                'label' => $text['text'] ?? null,
                'label_i18n' => $text['i18n'] ?? null,
            ], static fn ($v): bool => $v !== null);
            if (! isset($options[array_key_last($options)]['label'])) {
                $options[array_key_last($options)]['label'] = $options[array_key_last($options)]['value'];
            }
        }

        $sectionTexts = array_values(array_filter(array_map(fn (string $s): ?array => $this->text($s, $missing), $f['sections'])));
        $section = $sectionTexts !== [] ? implode(' > ', array_column($sectionTexts, 'text')) : null;
        $sectionI18n = null;
        if (array_filter(array_column($sectionTexts, 'i18n')) !== []) {
            $sectionI18n = implode(' > ', array_map(static fn (array $s): string => $s['i18n'] ?? $s['text'], $sectionTexts));
        }

        return [
            'ident' => $ident,
            'type' => $f['type'],
            'name' => $name,
            'id' => $f['id'],
            'label' => $label['text'] ?? null,
            'label_i18n' => $label['i18n'] ?? null,
            'label_source' => $label !== null ? $f['label_source'] : null,
            'label_dynamic' => $labelDynamic ?: null,
            'label_candidate' => $label === null ? ($candidate['text'] ?? null) : null,
            'label_candidate_i18n' => $label === null ? ($candidate['i18n'] ?? null) : null,
            'required' => $required,
            'required_source' => $required ? $requiredSource : null,
            'placeholder' => $placeholder['text'] ?? null,
            'placeholder_i18n' => $placeholder['i18n'] ?? null,
            'placeholder_source' => $placeholder !== null ? $f['placeholder_source'] : null,
            'help' => $help['text'] ?? null,
            'help_i18n' => $help['i18n'] ?? null,
            'help_source' => $help !== null ? $f['help_source'] : null,
            'options' => $options,
            'options_dynamic' => (bool) $f['options_dynamic'],
            'multiple' => (bool) $f['multiple'],
            'grouped' => (bool) ($f['grouped'] ?? false),
            'section' => $section,
            'section_i18n' => $sectionI18n,
            'form' => $f['form'],
            'view' => $f['view'],
            'line' => $f['line'],
            'in_loop' => (bool) $f['in_loop'],
            'via' => $f['via'],
            'js' => (bool) $f['js'],
            'order' => $f['order'],
            'conditions' => $f['conditions'] ?? [],
        ];
    }

    /**
     * @param  array<string,mixed>  $a
     * @param  array<string,int>  $used
     * @param  string[]  $missing
     * @return array<string,mixed>
     */
    private function action(array $a, array &$used, array &$missing): array
    {
        $label = $this->text($a['label_raw'], $missing);
        $ident = (string) ($a['id'] ?? '');
        if ($ident === '' && $a['implicit']) {
            $ident = 'form-'.$a['form'];
        }
        if ($ident === '' && $label !== null) {
            $ident = Slug::of($label['text']);
        }
        if ($ident === '') {
            $ident = $a['kind'].'-'.($a['order'] + 1);
        }

        return [
            'ident' => $this->unique($ident, $used),
            'kind' => $a['kind'],
            'id' => $a['id'],
            'label' => $label['text'] ?? null,
            'label_i18n' => $label['i18n'] ?? null,
            'target' => $a['target'],
            'data_targets' => $a['data_targets'] ?? [],
            'method' => $a['method'],
            'form' => $a['form'],
            'implicit' => (bool) $a['implicit'],
            'js' => (bool) $a['js'],
            'section' => ($s = array_values(array_filter(array_map(fn (string $x): ?array => $this->text($x, $missing), $a['sections'])))) !== [] ? implode(' > ', array_column($s, 'text')) : null,
            'view' => $a['view'],
            'line' => $a['line'],
            'order' => $a['order'],
            'conditions' => $a['conditions'] ?? [],
            'script' => $a['script'] ?? null,
        ];
    }

    /**
     * @param  string[]  $missing
     * @return array{text:string, i18n:?string}|null null for text that is empty once rendered
     */
    private function text(?string $raw, array &$missing): ?array
    {
        if ($raw === null || Text::isBlank($raw)) {
            return null;
        }
        $rendered = Text::render($raw, $this->translations !== null ? fn (string $key): ?string => $this->translations->get($key) : null);
        array_push($missing, ...$rendered['missing']);

        return $rendered['text'] === '' ? null : ['text' => $rendered['text'], 'i18n' => $rendered['i18n']];
    }

    /** @param string[] $missing */
    private function plain(?string $raw, array &$missing): ?string
    {
        return $this->text($raw, $missing)['text'] ?? null;
    }

    /** The `*` that marks a required field and the `:` that closes a label are not part of its words. */
    private function trimLabel(string $text, ?bool &$marker = null): string
    {
        $marker = false;
        $clean = trim($text);
        if (preg_match('/\s*\*+\s*$/u', $clean) === 1) {
            $marker = true;
            $clean = (string) preg_replace('/\s*\*+\s*$/u', '', $clean);
        }

        return trim((string) preg_replace('/\s*:\s*$/u', '', $clean));
    }

    /** @param array<string,int> $used */
    private function unique(string $ident, array &$used): string
    {
        $used[$ident] = ($used[$ident] ?? 0) + 1;

        return $used[$ident] === 1 ? $ident : $ident.'~'.$used[$ident];
    }
}
