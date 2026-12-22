<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

use Mapin\Functional\Script\JsxTree;

/**
 * Reads the fields and actions of a screen from its masked markup (BladeMasker + HtmlParser).
 *
 * What counts as a field: `<input>` (not hidden or a button), `<select>`, `<textarea>`, and the
 * Blade components whose name says what they are (`<x-form.select>`, `<x-input>`, a `control`
 * inside a `control-group`). What counts as an action: `<button>`, `<input type=submit|button>`, a
 * link that looks like a button, and a form that has no submit control of its own.
 *
 * Every text it returns is still marked text (see Text): translating it is the caller's job.
 */
final class SurfaceExtractor
{
    private const BUTTON_INPUTS = ['submit', 'button', 'reset', 'image'];

    /** A data attribute that names where a script sends the control's request: `data-url`, `data-url-prices`, `data-href`, `data-action`, `data-confirm-url` ... */
    private const DATA_TARGET = '/^:?data-(?:[a-z0-9]+-)*(?:url|href|action|route|endpoint)(?:-[a-z0-9]+)*$/';

    private const VERBS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const GROUP_LAST_SEGMENTS = ['control-group', 'form-group', 'field-group', 'form-item', 'form-field', 'field'];

    private const SECTION_CONTAINERS = ['card', 'box', 'panel', 'panel-default', 'widget', 'accordion-item', 'form-section', 'modal-content'];

    private const SECTION_HEADERS = ['card-header', 'card-title', 'panel-heading', 'panel-title', 'box-header', 'box-title', 'section-title', 'accordion-header', 'widget-title', 'form-section-title', 'modal-title'];

    private const HELP_CLASSES = ['form-text', 'help-block', 'help-text', 'hint', 'field-help', 'form-hint'];

    /** @var array<string,HtmlNode> */
    private array $byId = [];

    /** @var array<string,HtmlNode> */
    private array $labelByFor = [];

    /** @var array<string,string> */
    private array $tabLabels = [];

    /** @var array<int, array<string,mixed>> */
    private array $fields = [];

    /** @var array<int, array<string,mixed>> */
    private array $actions = [];

    /** @var array<int, array<string,mixed>> */
    private array $forms = [];

    /** @var array<string,int> */
    private array $unknownComponents = [];

    /** @var array<int,int> */
    private array $controlCount = [];

    /** @var array<int, string[]> */
    private array $sectionCache = [];

    /**
     * @param  array<string,string>  $componentMap  `x-my-select` => select|text|textarea|checkbox|radio|date|file|label|button|ignore
     * @param  string[]  $helpAttributes
     */
    public function __construct(
        private readonly BladeMasker $masker,
        private readonly array $componentMap = [],
        private readonly array $helpAttributes = ['data-help', 'data-ayuda'],
    ) {}

    /**
     * @return array{fields: array<int, array<string,mixed>>, actions: array<int, array<string,mixed>>, forms: array<int, array<string,mixed>>, unknown_components: array<string,int>}
     */
    public function extract(HtmlNode $root): array
    {
        $this->byId = $this->labelByFor = $this->tabLabels = $this->fields = $this->actions = $this->forms = $this->unknownComponents = $this->controlCount = $this->sectionCache = [];

        foreach ($root->descendants() as $node) {
            $id = $node->attr('id');
            if ($id !== null && $id !== '') {
                $this->byId[$id] ??= $node;
            }
            if ($node->tag === 'label' && ($for = $node->attr('for')) !== null && $for !== '') {
                $this->labelByFor[$for] ??= $node;
            }
            if ($this->isTabTrigger($node)) {
                $target = $this->targetId($node);
                if ($target !== null) {
                    $text = $node->textContent();
                    if ($text !== '') {
                        $this->tabLabels[$target] ??= $text;
                    }
                }
            }
        }

        $this->walk($root, null);
        $this->closeForms();
        $this->mergeGroups();

        ksort($this->unknownComponents);

        return ['fields' => $this->fields, 'actions' => $this->actions, 'forms' => $this->forms, 'unknown_components' => $this->unknownComponents];
    }

    private function walk(HtmlNode $node, ?int $form): void
    {
        foreach ($node->elements() as $el) {
            $this->visit($el, $form);
        }
    }

    private function visit(HtmlNode $el, ?int $form): void
    {
        $tag = $el->tag;

        if ($tag === 'form' || $this->componentKind($el) === 'form') {
            $this->walk($el, $this->openForm($el));

            return;
        }

        if ($tag === 'input') {
            $type = $this->inputType($el);
            if ($type === 'hidden') {
                return;
            }
            if (in_array($type, self::BUTTON_INPUTS, true)) {
                $this->addAction($el, $type === 'submit' || $type === 'image' ? 'submit' : 'button', $form, $el->attr('value') ?? '');

                return;
            }
            $this->addField($el, $type, $form, 'input');

            return;
        }
        if ($tag === 'select' || $tag === 'textarea') {
            $this->addField($el, $tag, $form, $tag);

            return;
        }
        if ($tag === 'button') {
            if ($this->isChrome($el)) {
                return;
            }
            $type = strtolower($el->attr('type') ?? '');
            $kind = $type === 'button' || $type === 'reset' ? 'button' : ($type === 'submit' || $form !== null ? 'submit' : 'button');
            $this->addAction($el, $kind, $form, $el->textContent());

            return;
        }
        if ($tag === 'a') {
            if (($el->hasClass('btn', 'button') || $this->hasClassPrefix($el, 'btn-') || $el->attr('role') === 'button') && ! $this->isChrome($el)) {
                $this->addAction($el, 'link', $form, $el->textContent());
            }
            $this->walk($el, $form);

            return;
        }

        if (str_starts_with($tag, 'x-') || str_starts_with($tag, 'x:')) {
            $kind = $this->componentKind($el);
            if ($kind === 'ignore') {
                return;
            }
            if ($kind === 'button') {
                $type = strtolower($el->attr('type') ?? '');
                $href = $el->attr('href', ':href');
                $actionKind = $href !== null ? 'link' : ($type === 'button' || $type === 'reset' ? 'button' : ($type === 'submit' || $form !== null ? 'submit' : 'button'));
                $this->addAction($el, $actionKind, $form, $el->attr('label', ':label', 'text', 'title') ?? $el->textContent());

                return;
            }
            if (in_array($kind, ['text', 'select', 'textarea', 'checkbox', 'radio', 'date', 'file'], true)) {
                if ($this->isNamed($el) || in_array($kind, ['checkbox', 'radio'], true)) {
                    $this->addField($el, $this->refineComponentType($kind, strtolower($el->attr('type') ?? '')), $form, $tag);

                    return;
                }
            }
            if ($kind === null && ! in_array($tag, ['x-slot', 'x-icon'], true) && ! $this->isLayoutComponent($tag) && ! $this->isGroupComponent($el)) {
                $this->unknownComponents[$tag] = ($this->unknownComponents[$tag] ?? 0) + 1;
            }
        }

        // A screen drawn by a script: an element that is no control but runs an action when
        // clicked (a row, a div, a span with `onClick`). Only the script reader marks these, so
        // a Blade view's elements never get here. A backdrop that closes its modal is chrome, and
        // so is a handle that resizes a column or a panel (`role="separator"`).
        if ($el->has(JsxTree::HANDLER_ATTR) && ! $this->isChrome($el) && ! $this->isBackdrop($el) && $el->attr('role') !== 'separator') {
            $this->addAction($el, 'clickable', $form, $this->ownText($el));
        }

        $this->walk($el, $form);
    }

    // ------------------------------------------------------------------ forms

    private function openForm(HtmlNode $el): int
    {
        // A form a script draws and submits itself has the verb its handler sends, not the GET a
        // form without `method` would.
        $scripted = $el->has(JsxTree::HANDLER_ATTR);
        $method = $el->attr('method') !== null || ! $scripted ? strtoupper($el->attr('method') ?? 'GET') : null;
        foreach ($el->descendants() as $d) {
            if ($d->tag === 'input' && $d->attr('name') === '_method' && ($v = $d->attr('value')) !== null && $v !== '') {
                $method = strtoupper($v);
            }
        }

        $index = count($this->forms);
        $this->forms[$index] = [
            'index' => $index + 1,
            'id' => $el->attr('id'),
            'method' => $method,
            'target' => $this->target($el, 'action', ':action'),
            'view' => $el->view,
            'line' => $el->line,
            'has_submit' => false,
            'fields' => 0,
            'handler' => $el->attr(JsxTree::HANDLER_ATTR),
            'js_submit' => $el->has('@submit') || $el->has('@submit.prevent') || $el->has('v-on:submit') || $el->has('wire:submit') || $el->has('wire:submit.prevent') || $el->has('onsubmit') || $el->has('x-on:submit'),
        ];

        return $index;
    }

    /** A form with no submit control of its own still submits (Enter, or JavaScript): it gets an implicit action. */
    private function closeForms(): void
    {
        foreach ($this->forms as $index => $form) {
            if (! $form['has_submit'] && $form['fields'] > 0) {
                $this->actions[] = [
                    'kind' => 'submit',
                    'id' => $form['id'],
                    'label_raw' => '',
                    'target' => $form['target'],
                    'method' => $form['method'],
                    'form' => $form['index'],
                    'sections' => [],
                    'view' => $form['view'],
                    'line' => $form['line'],
                    'implicit' => true,
                    'js' => (bool) $form['js_submit'] || $form['handler'] !== null,
                    'order' => 1_000_000 + $index,
                ] + array_filter(['handler' => $form['handler']], static fn ($v): bool => $v !== null);
            }
        }
    }

    // ------------------------------------------------------------------ fields

    private function addField(HtmlNode $el, string $type, ?int $form, string $via): void
    {
        if ($form !== null) {
            $this->forms[$form]['fields']++;
        }

        $name = $this->prop($el, 'name') ?? $el->attr('wire:model', 'wire:model.defer', 'wire:model.live', 'x-model', 'v-model');
        $id = $el->attr('id');
        [$label, $labelSource, $candidate] = $this->labelOf($el);

        $required = false;
        $requiredSource = null;
        if ($el->has('required') || $el->attr('aria-required') === 'true' || $el->attr(':required') === 'true') {
            $required = true;
            $requiredSource = 'attribute';
        } elseif ($el->has('data-mapin-dyn-required')) {
            $required = true;
            $requiredSource = 'conditional';
        } elseif (preg_match('/(^|\|)\s*required\s*(\||$)/', (string) ($el->attr('rules', ':rules', 'data-rules') ?? '')) === 1) {
            $required = true;
            $requiredSource = 'rules';
        }

        [$help, $helpSource] = $this->helpOf($el);

        $options = [];
        $dynamic = false;
        $placeholder = $this->prop($el, 'placeholder');
        $placeholderSource = $placeholder !== null ? 'attribute' : null;
        if ($type === 'select') {
            foreach ($el->descendants() as $option) {
                if ($option->tag !== 'option') {
                    continue;
                }
                if ($option->loops > $el->loops) {
                    $dynamic = true;

                    continue;
                }
                $value = $option->attr('value');
                $text = $option->textContent();
                if ($value === null || $value === '') {
                    if ($placeholder === null && $text !== '') {
                        $placeholder = $text;
                        $placeholderSource = 'empty_option';
                    }

                    continue;
                }
                $options[] = ['value' => $value, 'label_raw' => $text];
            }
            if ($el->has(':options') || $el->has('options') || $el->has('v-for') || $el->has('x-for')) {
                $dynamic = true;
            }
        }

        $this->fields[] = [
            'type' => $type,
            'name' => $name,
            'id' => $id,
            'label_raw' => $label,
            'label_source' => $labelSource,
            'label_candidate_raw' => $candidate,
            'required' => $required,
            'required_source' => $requiredSource,
            'placeholder_raw' => $placeholder,
            'placeholder_source' => $placeholderSource,
            'help_raw' => $help,
            'help_source' => $helpSource,
            'options' => $options,
            'options_dynamic' => $dynamic,
            'multiple' => $el->has('multiple') || str_ends_with((string) $name, '[]'),
            'value' => $type === 'radio' || $type === 'checkbox' ? $el->attr('value') : null,
            'legend_raw' => $type === 'radio' || $type === 'checkbox' ? $this->legendOf($el) : null,
            'sections' => $this->sectionsOf($el),
            'form' => $form !== null ? $form + 1 : null,
            'view' => $el->view,
            'line' => $el->line,
            'in_loop' => $el->loops > 0,
            'via' => $via,
            'js' => $this->hasJsHandler($el),
            'order' => count($this->fields),
        ] + $this->scriptOf($el, null);
    }

    /**
     * Radio buttons (and checkboxes that share a name) are one question with several answers:
     * a single field whose options are the buttons.
     */
    private function mergeGroups(): void
    {
        $merged = [];
        $seen = [];
        foreach ($this->fields as $field) {
            $groupable = in_array($field['type'], ['radio', 'checkbox'], true) && $field['name'] !== null && $field['name'] !== '';
            if (! $groupable) {
                $merged[] = $field;

                continue;
            }
            $group = $field['type'].'|'.($field['form'] ?? 0).'|'.rtrim((string) $field['name'], '[]').'|'.($field['in_loop'] ? 'l' : '');
            if (! isset($seen[$group])) {
                $seen[$group] = count($merged);
                $merged[] = $field + ['_members' => []];
            }
            $first = &$merged[$seen[$group]];
            $first['_members'][] = $field;
            unset($first);
        }

        $out = [];
        foreach ($merged as $field) {
            $members = $field['_members'] ?? null;
            unset($field['_members']);
            if ($members !== null && count($members) > 1) {
                $field['options'] = array_map(static fn (array $m): array => ['value' => (string) ($m['value'] ?? ''), 'label_raw' => (string) ($m['label_raw'] ?? '')], $members);
                $field['label_raw'] = $field['legend_raw'];
                $field['label_source'] = $field['legend_raw'] !== null ? 'legend' : null;
                $field['label_candidate_raw'] = null;
                if ($field['legend_raw'] !== null && $field['sections'] !== [] && end($field['sections']) === $field['legend_raw']) {
                    array_pop($field['sections']);
                }
                $field['required'] = (bool) array_filter(array_column($members, 'required'));
                $field['multiple'] = $field['type'] === 'checkbox';
                $field['grouped'] = true;
            }
            $out[] = $field;
        }
        foreach ($out as $i => &$field) {
            $field['order'] = $i;
        }
        unset($field);
        $this->fields = $out;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} label, how it was tied to the field, and a nearby label that was not tied to it */
    private function labelOf(HtmlNode $el): array
    {
        $own = $el->attr('label', ':label');
        if ($own !== null) {
            $text = str_starts_with((string) array_key_first(array_intersect_key($el->attrs, [':label' => 1, 'label' => 1])), ':')
                ? $this->masker->literalOf($own)
                : $own;
            if ($text !== null && ! Text::isBlank($text)) {
                return [$text, 'attribute', null];
            }
        }

        $id = $el->attr('id');
        if ($id !== null && $id !== '' && isset($this->labelByFor[$id])) {
            $text = $this->labelByFor[$id]->textContent($el);
            if (! Text::isBlank($text)) {
                return [$text, 'for', null];
            }
        }
        for ($p = $el->parent; $p !== null; $p = $p->parent) {
            if ($p->tag === 'label') {
                $text = $p->textContent($el);
                if (! Text::isBlank($text)) {
                    return [$text, 'wrapping', null];
                }

                break;
            }
        }
        foreach (['aria-label', ':aria-label'] as $name) {
            $text = $el->attr($name);
            if ($text !== null && ! Text::isBlank($text)) {
                return [$name[0] === ':' ? $this->masker->literalOf($text) : $text, 'aria', null];
            }
        }
        $by = $el->attr('aria-labelledby');
        if ($by !== null && isset($this->byId[$by])) {
            $text = $this->byId[$by]->textContent();
            if (! Text::isBlank($text)) {
                return [$text, 'aria', null];
            }
        }

        // Inside a component that groups a label with its control, the pair is the declared association.
        for ($p = $el->parent, $depth = 0; $p !== null && $depth < 3; $p = $p->parent, $depth++) {
            if (! $this->isGroupComponent($p) || $this->controlsIn($p) !== 1) {
                continue;
            }
            foreach ($p->descendants() as $d) {
                if (($d->tag === 'label' || $this->componentKind($d) === 'label') && ! $d->isAncestorOf($el)) {
                    $text = $d->textContent($el);
                    if (! Text::isBlank($text)) {
                        return [$text, 'group', null];
                    }
                }
            }
        }

        // A `title` is a tooltip, often a sentence about the control: it is help, never the label.
        return [null, null, $this->candidateLabel($el)];
    }

    /** The legend of the fieldset a radio button or checkbox sits in: the question the group answers. */
    private function legendOf(HtmlNode $el): ?string
    {
        for ($p = $el->parent; $p !== null; $p = $p->parent) {
            if ($p->tag === 'fieldset') {
                foreach ($p->elements() as $c) {
                    if ($c->tag === 'legend') {
                        $text = $c->textContent();

                        return Text::isBlank($text) ? null : $text;
                    }
                }

                return null;
            }
        }

        return null;
    }

    /** A label in the same small container, not tied to the control by `for`, nesting or a component. Reported, never used as the label. */
    private function candidateLabel(HtmlNode $el): ?string
    {
        for ($p = $el->parent, $depth = 0; $p !== null && $p->tag !== HtmlNode::ROOT && $depth < 2; $p = $p->parent, $depth++) {
            if (in_array($p->tag, ['form', 'body', 'table', 'tbody', 'tr'], true) || $this->controlsIn($p) !== 1) {
                continue;
            }
            foreach ($p->descendants() as $d) {
                if ($d->tag === 'label' && ! $d->isAncestorOf($el)) {
                    $text = $d->textContent();
                    if (! Text::isBlank($text)) {
                        return $text;
                    }
                }
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function helpOf(HtmlNode $el): array
    {
        foreach ($this->helpAttributes as $name) {
            $v = $el->attr($name);
            if ($v !== null && ! Text::isBlank($v)) {
                return [$v, 'data'];
            }
        }
        $own = $this->prop($el, 'help') ?? $this->prop($el, 'hint') ?? $this->prop($el, 'description');
        if ($own !== null && ! Text::isBlank($own)) {
            return [$own, 'attribute'];
        }
        $by = $el->attr('aria-describedby');
        if ($by !== null) {
            foreach (preg_split('/\s+/', trim($by)) ?: [] as $ref) {
                if (isset($this->byId[$ref])) {
                    $text = $this->byId[$ref]->textContent();
                    if (! Text::isBlank($text)) {
                        return [$text, 'aria'];
                    }
                }
            }
        }

        $anchor = $el->parent !== null && $el->parent->hasClass('input-group') ? $el->parent : $el;
        $siblings = $anchor->parent !== null ? $anchor->parent->elements() : [];
        $at = array_search($anchor, $siblings, true);
        if ($at !== false) {
            foreach (array_slice($siblings, $at + 1, 2) as $next) {
                if ($next->tag === 'small' || $next->hasClass(...self::HELP_CLASSES)) {
                    $text = $next->textContent();
                    if (! Text::isBlank($text)) {
                        return [$text, 'sibling'];
                    }
                }
            }
        }

        $title = $el->attr('title');
        if ($title !== null && ! Text::isBlank($title)) {
            return [$title, 'title'];
        }

        return [null, null];
    }

    // ------------------------------------------------------------------ actions

    private function addAction(HtmlNode $el, string $kind, ?int $form, string $rawLabel): void
    {
        if ($form !== null && $kind === 'submit') {
            $this->forms[$form]['has_submit'] = true;
        }
        $label = trim($rawLabel) !== '' ? $rawLabel : ($el->attr('aria-label', 'title') ?? '');

        $targetAttr = $kind === 'link' ? ['href', ':href'] : ['formaction', ':formaction'];
        $target = $this->target($el, ...$targetAttr);
        $method = null;
        if ($kind === 'submit') {
            $target ??= $form !== null ? $this->forms[$form]['target'] : null;
            $method = $form !== null ? $this->forms[$form]['method'] : null;
        }
        // A control with nowhere to go of its own, whose script sends the request to the URL a data
        // attribute holds: that is where it goes. The verb is the one `data-method` says, or unknown.
        $dataTargets = $target === null ? $this->dataTargets($el) : [];
        if ($dataTargets !== []) {
            $verb = strtoupper(trim($el->attr('data-method') ?? ''));
            $method = in_array($verb, self::VERBS, true) ? $verb : null;
        }

        $this->actions[] = [
            'kind' => $kind,
            'id' => $el->attr('id'),
            'label_raw' => $label,
            'target' => $target,
            'data_targets' => $dataTargets,
            'method' => $method,
            'form' => $form !== null ? $form + 1 : null,
            'sections' => $this->sectionsOf($el),
            'view' => $el->view,
            'line' => $el->line,
            'implicit' => false,
            'js' => $this->hasJsHandler($el),
            'order' => count($this->actions),
        ] + $this->scriptOf($el, $kind === 'submit' && $form !== null ? ($this->forms[$form]['handler'] ?? null) : null);
    }

    /**
     * What a screen drawn by a script (Script\JsxTree) says of a control: the conditions it is shown
     * under, outermost first, and the event handler that runs when it is used (its own, or the
     * form's `onSubmit` for a submit button). Nothing for markup that has neither.
     *
     * @return array<string,mixed>
     */
    private function scriptOf(HtmlNode $el, ?string $formHandler): array
    {
        $conditions = [];
        for ($n = $el; $n !== null; $n = $n->parent) {
            $own = $n->attr(JsxTree::IF_ATTR);
            if ($own !== null && $own !== '') {
                array_unshift($conditions, ...explode(JsxTree::CONDITION_SEPARATOR, $own));
            }
        }
        $handler = $el->attr(JsxTree::HANDLER_ATTR) ?? $formHandler;
        $change = $el->attr(JsxTree::CHANGE_ATTR);

        return array_filter([
            'conditions' => array_values(array_unique($conditions)),
            'handler' => $handler,
            'change_handler' => $change,
        ], static fn ($v): bool => $v !== null && $v !== []);
    }

    /**
     * Where a form or a link goes: a named route, or a path.
     *
     * @return array{route: ?string, path: ?string}|null
     */
    private function target(HtmlNode $el, string ...$attrs): ?array
    {
        foreach ($attrs as $attr) {
            $raw = $el->attr($attr);
            if ($raw === null) {
                continue;
            }
            if ($attr[0] === ':') {
                $raw = $this->masker->literalOf($raw);
                if ($raw === null) {
                    continue;
                }
            }
            $raw = trim($raw);
            if ($raw === '' || $raw === '#' || str_starts_with($raw, 'javascript:') || str_starts_with($raw, 'mailto:') || str_starts_with($raw, 'tel:')) {
                continue;
            }
            if (preg_match('/^\x02route:(.*?)\x03/s', $raw, $m) === 1) {
                return ['route' => $m[1], 'path' => null];
            }
            $path = $this->pathOf($raw);
            if ($path === null) {
                continue;
            }

            return ['route' => null, 'path' => $path];
        }

        return null;
    }

    /**
     * The URLs a control's data attributes name, in the order they are written: only values built
     * with `route()` or `url()`, so a `data-url` holding an image, or a literal a script may never
     * request, is not a destination. A ternary (`$edit ? route('a') : route('b')`) names both.
     *
     * @return array<int, array{attr: string, route: ?string, path: ?string}>
     */
    private function dataTargets(HtmlNode $el): array
    {
        $out = [];
        foreach ($el->attrs as $name => $value) {
            if ($value === true || preg_match(self::DATA_TARGET, $name) !== 1) {
                continue;
            }
            if ($name[0] === ':') {
                $value = $this->masker->literalOf($value);
                if ($value === null) {
                    continue;
                }
            }
            $attr = ltrim($name, ':');
            if (preg_match_all('/\x02route:(.*?)\x03/s', $value, $m) > 0) {
                foreach ($m[1] as $route) {
                    $out[$route] ??= ['attr' => $attr, 'route' => $route, 'path' => null];
                }

                continue;
            }
            // The masker joins the two branches of a ternary with " / ".
            foreach (explode(' / ', $value) as $branch) {
                if (! str_contains($branch, Text::OPEN.'url:') || ($path = $this->pathOf($branch)) === null) {
                    continue;
                }
                $out['/'.$path] ??= ['attr' => $attr, 'route' => null, 'path' => $path];
            }
        }

        return array_values($out);
    }

    /** The path of a masked URL, without scheme, host, query or fragment; null when nothing of it is known. */
    private function pathOf(string $raw): ?string
    {
        $path = (string) preg_replace_callback('/\x02(url|v|route|t):(.*?)\x03/s', static fn (array $m): string => $m[1] === 'url' ? $m[2] : ($m[1] === 'v' ? '{}' : ''), $raw);
        $path = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $path);
        $path = trim((string) preg_replace('/[?#].*$/s', '', $path), '/');

        return $path === '' || $path === '{}' ? null : $path;
    }

    private function hasJsHandler(HtmlNode $el): bool
    {
        foreach (array_keys($el->attrs) as $name) {
            if (str_starts_with($name, 'on') && strlen($name) > 2 && ctype_alpha($name[2]) && $name !== 'one'
                || str_starts_with($name, '@') || str_starts_with($name, 'x-on:') || str_starts_with($name, 'v-on:')
                || str_starts_with($name, 'wire:click') || str_starts_with($name, 'ng-click')) {
                return true;
            }
        }

        return false;
    }

    /** A button that only drives the page's own widgets: closing a modal, switching a tab, opening a menu. Not something the screen does. */
    private function isChrome(HtmlNode $el): bool
    {
        if ($el->has('data-dismiss') || $el->has('data-bs-dismiss') || $el->attr('role') === 'tab' || $el->hasClass('close', 'btn-close', 'navbar-toggler')) {
            return true;
        }
        foreach (['data-toggle', 'data-bs-toggle'] as $name) {
            if (in_array($el->attr($name), ['tab', 'pill', 'collapse', 'dropdown', 'tooltip', 'popover'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text of a clickable row or box without the text of the controls inside it, which are
     * actions of their own: a row with a Delete button is the row, not "Name Delete".
     */
    private function ownText(HtmlNode $el): string
    {
        $parts = [];
        foreach ($el->children as $child) {
            if ($child->isText()) {
                $parts[] = $child->text;
            } elseif (! in_array($child->tag, ['button', 'a', 'input', 'select', 'textarea', 'script', 'style', 'template', 'small', 'option'], true) && ! $child->has(JsxTree::HANDLER_ATTR)) {
                $parts[] = $this->ownText($child);
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    /**
     * A modal's backdrop: drawn over the whole screen, or a class that says so. An `overlay`
     * class is a backdrop only when its click closes something: `card-img-overlay` is a card's
     * content, and its click does what the card does.
     */
    private function isBackdrop(HtmlNode $el): bool
    {
        if ($el->has(JsxTree::OVERLAY_ATTR) || $el->attr('role') === 'presentation') {
            return true;
        }
        foreach ($el->classes() as $class) {
            if (preg_match('/(^|[-_])backdrop($|[-_])|^modal$/', $class) === 1
                || preg_match('/(^|[-_])overlay($|[-_])/', $class) === 1 && $el->has(JsxTree::CLOSES_ATTR)) {
                return true;
            }
        }

        return false;
    }

    private function hasClassPrefix(HtmlNode $el, string $prefix): bool
    {
        foreach ($el->classes() as $class) {
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ sections

    /** @return string[] raw texts, outermost first */
    private function sectionsOf(HtmlNode $el): array
    {
        $chain = [];
        for ($p = $el->parent; $p !== null && $p->tag !== HtmlNode::ROOT; $p = $p->parent) {
            $chain[] = $p;
        }
        $sections = [];
        foreach (array_reverse($chain) as $ancestor) {
            $label = $this->sectionLabel($ancestor, $el);
            if ($label !== null && ($sections === [] || end($sections) !== $label)) {
                $sections[] = $label;
            }
        }

        return $sections;
    }

    private function sectionLabel(HtmlNode $a, HtmlNode $inside): ?string
    {
        $key = spl_object_id($a);
        if (array_key_exists($key, $this->sectionCache)) {
            $cached = $this->sectionCache[$key];

            return $cached[0] ?? null;
        }
        $label = null;

        if ($a->attr('role') === 'tabpanel' || $a->hasClass('tab-pane', 'tabpanel', 'tab-content-pane')) {
            $id = $a->attr('id');
            $by = $a->attr('aria-labelledby');
            $label = ($id !== null ? ($this->tabLabels[$id] ?? null) : null)
                ?? ($by !== null && isset($this->byId[$by]) ? $this->byId[$by]->textContent() : null);
        } elseif ($a->tag === 'fieldset') {
            foreach ($a->elements() as $c) {
                if ($c->tag === 'legend') {
                    $label = $c->textContent();

                    break;
                }
            }
        } elseif ($a->tag === 'details') {
            foreach ($a->elements() as $c) {
                if ($c->tag === 'summary') {
                    $label = $c->textContent();

                    break;
                }
            }
        } elseif ($a->hasClass(...self::SECTION_CONTAINERS)) {
            $label = $this->headerOf($a, $inside);
        }

        $label = $label !== null && ! Text::isBlank($label) ? $label : null;
        $this->sectionCache[$key] = $label !== null ? [$label] : [];

        return $label;
    }

    private function headerOf(HtmlNode $container, HtmlNode $inside): ?string
    {
        foreach ($container->descendants() as $d) {
            if ($d->isAncestorOf($inside) || $d === $inside) {
                continue;
            }
            if ($d->hasClass(...self::SECTION_HEADERS) || in_array($d->tag, ['h2', 'h3', 'h4', 'h5'], true)) {
                // Only a header of this container, not of a card nested in it.
                $owner = $d->parent;
                while ($owner !== null && ! $owner->hasClass(...self::SECTION_CONTAINERS)) {
                    $owner = $owner->parent;
                }
                if ($owner === $container) {
                    $text = $d->textContent();
                    if (! Text::isBlank($text)) {
                        return $text;
                    }
                }
            }
        }

        return null;
    }

    private function isTabTrigger(HtmlNode $n): bool
    {
        return $n->attr('role') === 'tab'
            || in_array($n->attr('data-toggle'), ['tab', 'pill'], true)
            || in_array($n->attr('data-bs-toggle'), ['tab', 'pill'], true);
    }

    private function targetId(HtmlNode $n): ?string
    {
        foreach (['data-bs-target', 'data-target', 'href', 'aria-controls'] as $attr) {
            $v = $n->attr($attr);
            if ($v !== null && $v !== '') {
                return ltrim($v, '#');
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ components and helpers

    private function inputType(HtmlNode $el): string
    {
        $type = strtolower(trim($el->attr('type') ?? 'text'));

        return $type === '' || str_contains($type, Text::OPEN) ? 'text' : $type;
    }

    /** The marked text of an attribute, written plain (`label="x"`) or bound (`:label="__('x')"`). */
    private function prop(HtmlNode $el, string $name): ?string
    {
        $plain = $el->attr($name);
        if ($plain !== null) {
            return $plain;
        }
        $bound = $el->attr(':'.$name, 'v-bind:'.$name);

        return $bound !== null ? $this->masker->literalOf($bound) : null;
    }

    private function isNamed(HtmlNode $el): bool
    {
        return $el->has('name') || $el->has(':name') || $el->has('id') || $el->has('wire:model') || $el->has('x-model') || $el->has('v-model') || $el->has(JsxTree::CONTROLLED_ATTR);
    }

    private function isLayoutComponent(string $tag): bool
    {
        return preg_match('/(?:^|[.:-])(?:layout|app|guest|card|modal|slot|icon|alert|badge|container|section|tabs?|panel|table|dropdown|link|nav|breadcrumb|pagination)(?:$|[.:-])/', $tag) === 1;
    }

    private function isGroupComponent(HtmlNode $n): bool
    {
        if (! str_starts_with($n->tag, 'x-') && ! str_starts_with($n->tag, 'x:')) {
            return false;
        }
        $segments = preg_split('/[.:\/]+/', substr($n->tag, 2)) ?: [];

        return in_array(end($segments), self::GROUP_LAST_SEGMENTS, true);
    }

    /** How many controls (fields) sit inside a node. */
    private function controlsIn(HtmlNode $n): int
    {
        $key = spl_object_id($n);
        if (isset($this->controlCount[$key])) {
            return $this->controlCount[$key];
        }
        $count = 0;
        foreach ($n->descendants() as $d) {
            if ($d->tag === 'input') {
                $type = $this->inputType($d);
                $count += $type !== 'hidden' && ! in_array($type, self::BUTTON_INPUTS, true) ? 1 : 0;
            } elseif ($d->tag === 'select' || $d->tag === 'textarea') {
                $count++;
            } elseif (in_array($this->componentKind($d), ['text', 'select', 'textarea', 'checkbox', 'radio', 'date', 'file'], true)) {
                $count++;
            }
        }

        return $this->controlCount[$key] = $count;
    }

    private function componentKind(HtmlNode $el): ?string
    {
        $tag = $el->tag;
        if (! str_starts_with($tag, 'x-') && ! str_starts_with($tag, 'x:')) {
            return null;
        }
        $name = substr($tag, 2);
        foreach ([$tag, $name] as $candidate) {
            if (isset($this->componentMap[$candidate])) {
                return $this->componentMap[$candidate];
            }
        }
        $segments = preg_split('/[.:\/]+/', $name) ?: [];
        $last = (string) end($segments);

        return match (true) {
            $last === 'form' => 'form',
            (bool) preg_match('/^(?:label|form-label|field-label)$/', $last) => 'label',
            (bool) preg_match('/button|btn|submit/', $last) => 'button',
            (bool) preg_match('/textarea/', $last) => 'textarea',
            (bool) preg_match('/select|combobox/', $last) && ! str_contains($last, 'selected') => 'select',
            (bool) preg_match('/checkbox|switch|toggle/', $last) => 'checkbox',
            (bool) preg_match('/radio/', $last) => 'radio',
            (bool) preg_match('/date|time|calendar/', $last) => 'date',
            (bool) preg_match('/file|upload|dropzone/', $last) => 'file',
            (bool) preg_match('/^(?:input|text|control|field|number|email|password|money|currency|textfield)$|input$/', $last) => 'text',
            default => null,
        };
    }

    /** `<x-form.control type="select">`: the `type` attribute says what the generic control is. */
    private function refineComponentType(string $kind, string $type): string
    {
        if ($type === '' || str_contains($type, Text::OPEN)) {
            return match ($kind) {
                'text' => 'text',
                default => $kind,
            };
        }

        return match (true) {
            in_array($type, ['select', 'multiselect', 'multi-select'], true) => 'select',
            $type === 'textarea' => 'textarea',
            in_array($type, ['switch', 'toggle', 'checkbox'], true) => 'checkbox',
            $type === 'radio' => 'radio',
            in_array($type, ['image', 'file'], true) => 'file',
            in_array($type, ['date', 'datetime', 'datetime-local', 'time'], true) => 'date',
            $kind === 'text' => $type,
            default => $kind,
        };
    }
}
