<?php

/**
 * Simple view: a large-print, easy-to-use view of a webtrees family tree.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

declare(strict_types=1);

namespace SimpleView;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Http\Middleware\AuthMember;
use Fisharebest\Webtrees\Http\Middleware\AuthNotRobot;
use Fisharebest\Webtrees\Http\RequestHandlers\Logout;
use Fisharebest\Webtrees\Http\RequestHandlers\TreePage;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleMenuInterface;
use Fisharebest\Webtrees\Module\ModuleMenuTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function e;
use function response;
use function route;

/**
 * Pages are read-only and are built from webtrees' own objects, so every
 * webtrees privacy rule (login, living people, private facts, media access)
 * still applies.
 */
class SimpleViewModule extends AbstractModule implements ModuleCustomInterface, ModuleMenuInterface, RequestHandlerInterface
{
    use ModuleCustomTrait;
    use ModuleMenuTrait;

    private const string ROUTE_HOME   = 'simple-view-home';
    private const string ROUTE_PERSON = 'simple-view-person';
    private const string ROUTE_TREE   = 'simple-view-tree';

    // Ancestors shown on the tree page: 1 = parents, 2 = grandparents, 3 = great-grandparents.
    private const int TREE_GENERATIONS = 3;

    // Facts that are shown elsewhere on the page or mean nothing to a casual reader.
    private const array HIDDEN_FACTS = [
        'NAME', 'SEX', 'SOUR', 'OBJE', 'NOTE', 'CHAN', 'FAMC', 'FAMS', 'RIN', 'RFN', 'AFN', 'REFN',
        '_UID', '_FSFTID', '_WT_OBJE_SORT', 'SUBM', 'ASSO', '_ASSO',
    ];

    private const int MAX_SEARCH_RESULTS = 60;

    public function title(): string
    {
        return I18N::translate('Simple view');
    }

    public function description(): string
    {
        return I18N::translate('A large-print view of the family tree, with big buttons and no menus, for people who find the full site confusing.');
    }

    public function customModuleAuthorName(): string
    {
        return 'Simple view contributors';
    }

    public function customModuleVersion(): string
    {
        return '0.2.0';
    }

    public function customModuleSupportUrl(): string
    {
        return '';
    }

    public function resourcesFolder(): string
    {
        return __DIR__ . '/resources/';
    }

    public function boot(): void
    {
        $map = Registry::routeFactory()->routeMap();

        $map->get(self::ROUTE_HOME, '/tree/{tree}/simple', $this)
            ->extras(['middleware' => [AuthNotRobot::class, AuthMember::class]]);

        $map->get(self::ROUTE_PERSON, '/tree/{tree}/simple/{xref}', $this)
            ->extras(['middleware' => [AuthNotRobot::class, AuthMember::class]]);

        $map->get(self::ROUTE_TREE, '/tree/{tree}/simple-tree/{xref}', $this)
            ->extras(['middleware' => [AuthNotRobot::class, AuthMember::class]]);
    }

    public function defaultMenuOrder(): int
    {
        return 1;
    }

    public function getMenu(Tree $tree): Menu|null
    {
        if (!Auth::isMember($tree)) {
            return null;
        }

        return new Menu($this->title(), route(self::ROUTE_HOME, ['tree' => $tree->name()]), 'menu-simple-view');
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleMenuInterface::class, $tree, $user);

        $route = Validator::attributes($request)->route()->name;

        if ($route === self::ROUTE_PERSON || $route === self::ROUTE_TREE) {
            $xref       = Validator::attributes($request)->isXref()->string('xref');
            $individual = Registry::individualFactory()->make($xref, $tree);
            $individual = Auth::checkIndividualAccess($individual, false, true);
            $content    = $route === self::ROUTE_TREE ? $this->treePage($individual) : $this->personPage($individual);

            return $this->page($tree, strip_tags($individual->fullName()), $content, $individual->url());
        }

        $query = trim(Validator::queryParams($request)->string('q', ''));

        return $this->page($tree, $this->title(), $this->homePage($tree, $tree->significantIndividual($user), $query), route(TreePage::class, ['tree' => $tree->name()]));
    }

    private function homePage(Tree $tree, Individual $start, string $query): string
    {
        $html  = '<h1>' . e($tree->title()) . '</h1>';
        $html .= '<form class="search" method="get" action="' . e(route(self::ROUTE_HOME, ['tree' => $tree->name()])) . '" role="search">';
        $html .= $this->hiddenRouteFields(route(self::ROUTE_HOME, ['tree' => $tree->name()]));
        $html .= '<label for="q">' . I18N::translate('Find a person') . '</label>';
        $html .= '<div class="search-row"><input id="q" name="q" type="search" autocomplete="off" value="' . e($query) . '" placeholder="' . e(I18N::translate('Type a name')) . '">';
        $html .= '<button type="submit">' . I18N::translate('Search') . '</button></div></form>';

        if ($query !== '') {
            $terms   = preg_split('/\s+/u', $query) ?: [];
            $results = Registry::container()->get(SearchService::class)
                ->searchIndividualNames([$tree], $terms, 0, self::MAX_SEARCH_RESULTS)
                ->filter(static fn (Individual $individual): bool => $individual->canShowName())
                ->unique(static fn (Individual $individual): string => $individual->xref())
                ->sortBy(static fn (Individual $individual): string => $individual->sortName());

            if ($results->isEmpty()) {
                $html .= '<p class="notice">' . I18N::translate('No one was found with this name. Try typing only a first name or only a surname.') . '</p>';
            } else {
                $html .= '<h2>' . I18N::translate('People found') . '</h2><div class="cards">';
                foreach ($results as $individual) {
                    $html .= $this->card($individual, '');
                }
                $html .= '</div>';
            }
        }

        $html .= '<h2>' . I18N::translate('Start here') . '</h2><div class="cards">' . $this->card($start, '') . '</div>';
        $html .= '<p class="actions">' . $this->treeButton($start) . '</p>';
        $html .= '<p class="hint">' . I18N::translate('Tap a name to see that person, their family and their documents.') . '</p>';

        return $html;
    }

    private function personPage(Individual $individual): string
    {
        $html  = '<div class="person-head">' . $this->avatar($individual) . '<div>';
        $html .= '<h1>' . $individual->fullName() . '</h1>';
        $html .= '<p class="lifespan">' . strip_tags($individual->lifespan()) . '</p></div></div>';
        $html .= '<p class="actions">' . $this->treeButton($individual) . '</p>';

        $html .= $this->eventsSection($individual);
        $html .= $this->parentsSection($individual);
        $html .= $this->spousesSection($individual);
        $html .= $this->documentsSection($individual);

        return $html;
    }

    /**
     * A pedigree: the person on the left, their ancestors to the right (like a landscape tree),
     * and their spouses and children below. Tapping a box moves that person to the centre.
     * Slots use Ahnentafel numbers: 1 = the person, 2n = father of n, 2n + 1 = mother of n.
     */
    private function treePage(Individual $individual): string
    {
        $last  = 2 ** (self::TREE_GENERATIONS + 1);
        $slots = [1 => $individual];

        for ($n = 1; $n < $last / 2; $n++) {
            $family = ($slots[$n] ?? null)?->childFamilies()->first();
            $slots[2 * $n]     = $family instanceof Family ? $family->husband() : null;
            $slots[2 * $n + 1] = $family instanceof Family ? $family->wife() : null;
        }

        $rows = 2 ** self::TREE_GENERATIONS;
        $html = '';

        for ($n = 1; $n < $last; $n++) {
            $person = $slots[$n] ?? null;
            $child  = $slots[intdiv($n, 2)] ?? null;

            // Leave a gap where neither the person nor the child below them is known.
            if ($person === null && ($n === 1 || $child === null)) {
                continue;
            }

            $generation = strlen(decbin($n)) - 1;
            $span       = intdiv($rows, 2 ** $generation);
            $row        = ($n - 2 ** $generation) * $span + 1;
            $classes    = 'slot g' . $generation . ($n === 1 ? '' : ($n % 2 === 0 ? ' upper' : ' lower'));
            $has_more   = $person instanceof Individual && $person->childFamilies()->isNotEmpty();

            if ($has_more && $generation < self::TREE_GENERATIONS) {
                $classes .= ' has-parents';
            }

            $html .= '<div class="' . $classes . '" style="grid-column:' . ($generation + 1) . ';grid-row:' . $row . ' / span ' . $span . '">'
                . $this->treeBox($person, $n, $has_more) . '</div>';
        }

        $page  = '<h1 class="tree-title">' . I18N::translate('Family tree of %s', $individual->fullName()) . '</h1>';
        $page .= '<p class="hint">' . I18N::translate('Tap a person to place them at the start of the tree.') . '</p>';
        $page .= '<p class="actions"><a class="button primary" href="' . e(route(self::ROUTE_PERSON, ['tree' => $individual->tree()->name(), 'xref' => $individual->xref()])) . '">'
            . I18N::translate('See details and documents') . '</a></p>';
        $page .= '<div class="pedigree" style="grid-template-rows:repeat(' . $rows . ',auto)">' . $html . '</div>';

        $below = '';
        foreach ($individual->spouseFamilies() as $family) {
            $spouse = $family->spouse($individual);
            if ($spouse instanceof Individual) {
                $below .= $this->card($spouse, $this->spouseLabel($spouse), self::ROUTE_TREE);
            }
            foreach ($family->children() as $child) {
                $below .= $this->card($child, $this->childLabel($child), self::ROUTE_TREE);
            }
        }

        if ($below !== '') {
            $page .= '<section><h2>' . I18N::translate('Spouses and children') . '</h2><div class="cards">' . $below . '</div></section>';
        }

        return $page;
    }

    private function treeBox(Individual|null $person, int $slot, bool $has_more): string
    {
        if ($person === null) {
            return '<div class="box empty"><span class="relation">' . e($this->ancestorLabel($slot, $slot % 2 === 0 ? 'M' : 'F')) . '</span>'
                . '<span class="name">' . I18N::translate('Not recorded') . '</span></div>';
        }

        $label = $slot === 1 ? '' : '<span class="relation">' . e($this->ancestorLabel($slot, $person->sex())) . '</span>';
        $more  = $has_more ? '<span class="more" aria-hidden="true">›</span>' : '';
        $body  = $label . '<span class="name">' . $person->fullName() . '</span><span class="dates">' . strip_tags($person->lifespan()) . '</span>' . $more;
        $class = 'box sex-' . strtolower($person->sex()) . ($slot === 1 ? ' root' : '');

        if (!$person->canShow()) {
            return '<div class="' . $class . '">' . $body . '</div>';
        }

        // The person at the start of the tree opens their details; everyone else moves to the start.
        $route = $slot === 1 ? self::ROUTE_PERSON : self::ROUTE_TREE;
        $url   = route($route, ['tree' => $person->tree()->name(), 'xref' => $person->xref()]);

        return '<a class="' . $class . '" href="' . e($url) . '">' . $body . '</a>';
    }

    private function ancestorLabel(int $slot, string $sex): string
    {
        $generation = strlen(decbin($slot)) - 1;
        $male       = $sex === 'M';
        $female     = $sex === 'F';

        return match ($generation) {
            0       => '',
            1       => $male ? I18N::translate('Father') : ($female ? I18N::translate('Mother') : I18N::translate('Parent')),
            2       => $male ? I18N::translate('Grandfather') : ($female ? I18N::translate('Grandmother') : I18N::translate('Grandparent')),
            default => $male ? I18N::translate('Great-grandfather') : ($female ? I18N::translate('Great-grandmother') : I18N::translate('Great-grandparent')),
        };
    }

    private function treeButton(Individual $individual): string
    {
        $url = route(self::ROUTE_TREE, ['tree' => $individual->tree()->name(), 'xref' => $individual->xref()]);

        return '<a class="button primary" href="' . e($url) . '">' . I18N::translate('See in the family tree') . '</a>';
    }

    private function eventsSection(Individual $individual): string
    {
        $rows = '';

        foreach ($individual->facts([], true) as $fact) {
            if (in_array($this->tag($fact), self::HIDDEN_FACTS, true)) {
                continue;
            }

            $rows .= $this->factRow($fact);
        }

        return $rows === '' ? '' : '<section><h2>' . I18N::translate('Life events') . '</h2><dl class="events">' . $rows . '</dl></section>';
    }

    private function factRow(Fact $fact): string
    {
        $details = [];

        $value = trim($fact->value());
        if ($value !== '' && $value !== 'Y' && !str_starts_with($value, '@')) {
            $details[] = e($value);
        }

        if ($fact->date()->isOK()) {
            $details[] = $fact->date()->display();
        }

        $place = $fact->place()->fullName();
        if ($place !== '') {
            $details[] = $place;
        }

        if ($details === []) {
            $details[] = I18N::translate('Yes');
        }

        return '<div class="event"><dt>' . $fact->label() . '</dt><dd>' . implode('<br>', $details) . '</dd></div>';
    }

    private function parentsSection(Individual $individual): string
    {
        $family = $individual->childFamilies()->first();

        if (!$family instanceof Family) {
            return '';
        }

        $parents = '';
        foreach ([$family->husband(), $family->wife()] as $parent) {
            if ($parent instanceof Individual) {
                $parents .= $this->card($parent, $this->parentLabel($parent));
            }
        }

        $siblings = '';
        foreach ($family->children() as $child) {
            if ($child->xref() !== $individual->xref()) {
                $siblings .= $this->card($child, $this->siblingLabel($child));
            }
        }

        $html = '';
        if ($parents !== '') {
            $html .= '<section><h2>' . I18N::translate('Parents') . '</h2><div class="cards">' . $parents . '</div></section>';
        }
        if ($siblings !== '') {
            $html .= '<section><h2>' . I18N::translate('Brothers and sisters') . '</h2><div class="cards">' . $siblings . '</div></section>';
        }

        return $html;
    }

    private function spousesSection(Individual $individual): string
    {
        $html = '';

        foreach ($individual->spouseFamilies() as $family) {
            $spouse   = $family->spouse($individual);
            $marriage = $family->facts(['MARR'])->first();
            $children = $family->children();

            if ($spouse === null && $children->isEmpty()) {
                continue;
            }

            $html .= '<div class="family">';
            if ($spouse instanceof Individual) {
                $html .= '<div class="cards">' . $this->card($spouse, $this->spouseLabel($spouse)) . '</div>';
            }
            if ($marriage instanceof Fact) {
                $html .= '<dl class="events">' . $this->factRow($marriage) . '</dl>';
            }
            if ($children->isNotEmpty()) {
                $html .= '<h3>' . I18N::translate('Children') . '</h3><div class="cards">';
                foreach ($children as $child) {
                    $html .= $this->card($child, $this->childLabel($child));
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        return $html === '' ? '' : '<section><h2>' . I18N::translate('Spouses and children') . '</h2>' . $html . '</section>';
    }

    /**
     * Images linked to the person: inside source citations ("2 OBJE" under a SOUR)
     * and directly ("1 OBJE"). Each image is shown once, with the citation text as its caption.
     */
    private function documentsSection(Individual $individual): string
    {
        $tree      = $individual->tree();
        $documents = [];

        foreach ($individual->facts([], true) as $fact) {
            $context = in_array($this->tag($fact), ['SOUR', 'OBJE'], true) ? '' : strip_tags($fact->label());

            foreach ($this->citations($fact->gedcom()) as [$source_xref, $page, $media_xrefs]) {
                $source       = $source_xref === '' ? null : Registry::sourceFactory()->make($source_xref, $tree);
                $source_title = $source !== null && $source->canShow() ? strip_tags($source->fullName()) : '';

                foreach ($media_xrefs as $media_xref) {
                    $documents[$media_xref] ??= ['context' => [], 'source' => $source_title, 'page' => $page];
                    if ($context !== '' && !in_array($context, $documents[$media_xref]['context'], true)) {
                        $documents[$media_xref]['context'][] = $context;
                    }
                    if ($documents[$media_xref]['page'] === '' && $page !== '') {
                        $documents[$media_xref]['page'] = $page;
                    }
                }
            }
        }

        $items = '';
        foreach ($documents as $media_xref => $info) {
            $media = Registry::mediaFactory()->make((string) $media_xref, $tree);
            if ($media === null || !$media->canShow()) {
                continue;
            }

            $file = $media->firstImageFile();
            if ($file === null) {
                continue;
            }

            $title   = $info['source'] !== '' ? $info['source'] : strip_tags($media->fullName());
            $caption = '<strong>' . e(implode(', ', $info['context']) ?: $title) . '</strong>';
            if ($info['context'] !== [] && $title !== '') {
                $caption .= '<span>' . e($title) . '</span>';
            }
            if ($info['page'] !== '') {
                $caption .= '<span>' . e($info['page']) . '</span>';
            }

            $full   = $file->downloadUrl('inline');
            $items .= '<figure class="doc"><a href="' . e($full) . '" data-viewer>';
            $items .= '<img src="' . e($file->imageUrl(480, 640, 'contain')) . '" alt="' . e($title) . '" loading="lazy">';
            $items .= '</a><figcaption>' . $caption . '</figcaption></figure>';
        }

        if ($items === '') {
            return '';
        }

        return '<section id="documents"><h2>' . I18N::translate('Documents') . '</h2>'
            . '<p class="hint">' . I18N::translate('Tap a document to see it full size.') . '</p>'
            . '<div class="docs">' . $items . '</div></section>';
    }

    /**
     * @return array<array{0:string,1:string,2:array<string>}> source xref, page text, media xrefs
     */
    private function citations(string $gedcom): array
    {
        $lines     = explode("\n", $gedcom);
        $citations = [];
        $count     = count($lines);

        for ($i = 0; $i < $count; $i++) {
            if (preg_match('/^(\d+) OBJE @([^@]+)@$/', $lines[$i], $match) && ($i === 0 || !$this->insideCitation($lines, $i))) {
                $citations[] = ['', '', [$match[2]]];
                continue;
            }

            if (!preg_match('/^(\d+) SOUR @([^@]+)@$/', $lines[$i], $match)) {
                continue;
            }

            $level = (int) $match[1];
            $page  = '';
            $media = [];

            for ($j = $i + 1; $j < $count && (int) $lines[$j] > $level; $j++) {
                if (preg_match('/^' . ($level + 1) . ' PAGE (.*)$/', $lines[$j], $m)) {
                    $page = $m[1];
                    for ($k = $j + 1; $k < $count && preg_match('/^' . ($level + 2) . ' (CONC|CONT) ?(.*)$/', $lines[$k], $c); $k++) {
                        $page .= ($c[1] === 'CONT' ? ' ' : '') . $c[2];
                    }
                } elseif (preg_match('/^' . ($level + 1) . ' OBJE @([^@]+)@$/', $lines[$j], $m)) {
                    $media[] = $m[1];
                }
            }

            if ($media !== []) {
                $citations[] = [$match[2], $page, $media];
            }
        }

        return $citations;
    }

    /**
     * @param array<string> $lines
     */
    private function insideCitation(array $lines, int $index): bool
    {
        $level = (int) $lines[$index];

        for ($i = $index - 1; $i >= 0; $i--) {
            $parent_level = (int) $lines[$i];
            if ($parent_level < $level) {
                return str_contains($lines[$i], ' SOUR ');
            }
        }

        return false;
    }

    private function tag(Fact $fact): string
    {
        $parts = explode(':', $fact->tag());

        return end($parts);
    }

    private function card(Individual $individual, string $label, string $route = self::ROUTE_PERSON): string
    {
        $html  = $label === '' ? '' : '<span class="relation">' . e($label) . '</span>';
        $html .= '<span class="name">' . $individual->fullName() . '</span>';
        $html .= '<span class="dates">' . strip_tags($individual->lifespan()) . '</span>';
        $body  = $this->avatar($individual) . '<span class="card-text">' . $html . '</span>';

        if (!$individual->canShow()) {
            return '<div class="card">' . $body . '</div>';
        }

        $url = route($route, ['tree' => $individual->tree()->name(), 'xref' => $individual->xref()]);

        return '<a class="card" href="' . e($url) . '">' . $body . '</a>';
    }

    private function avatar(Individual $individual): string
    {
        $words    = preg_split('/\s+/u', trim(strip_tags($individual->fullName()))) ?: [];
        $words    = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^\p{L}/u', $word) === 1));
        $initials = '';
        if ($words !== []) {
            $initials = mb_substr($words[0], 0, 1);
            if (count($words) > 1) {
                $initials .= mb_substr(end($words), 0, 1);
            }
        }

        return '<span class="avatar sex-' . e(strtolower($individual->sex())) . '" aria-hidden="true">' . e(mb_strtoupper($initials)) . '</span>';
    }

    private function parentLabel(Individual $individual): string
    {
        return match ($individual->sex()) {
            'M'     => I18N::translate('Father'),
            'F'     => I18N::translate('Mother'),
            default => I18N::translate('Parent'),
        };
    }

    private function siblingLabel(Individual $individual): string
    {
        return match ($individual->sex()) {
            'M'     => I18N::translate('Brother'),
            'F'     => I18N::translate('Sister'),
            default => I18N::translate('Sibling'),
        };
    }

    private function spouseLabel(Individual $individual): string
    {
        return match ($individual->sex()) {
            'M'     => I18N::translate('Husband'),
            'F'     => I18N::translate('Wife'),
            default => I18N::translate('Spouse'),
        };
    }

    private function childLabel(Individual $individual): string
    {
        return match ($individual->sex()) {
            'M'     => I18N::translate('Son'),
            'F'     => I18N::translate('Daughter'),
            default => I18N::translate('Child'),
        };
    }

    /**
     * Without pretty URLs, the route is a query parameter and must survive a GET form.
     */
    private function hiddenRouteFields(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $html = '';
        foreach ($params as $name => $value) {
            if (is_string($value)) {
                $html .= '<input type="hidden" name="' . e((string) $name) . '" value="' . e($value) . '">';
            }
        }

        return $html;
    }

    private function page(Tree $tree, string $title, string $content, string $full_version_url): ResponseInterface
    {
        $home = route(self::ROUTE_HOME, ['tree' => $tree->name()]);
        $html = '<!DOCTYPE html><html lang="' . e(I18N::languageTag()) . '" dir="' . e(I18N::direction()) . '"><head>'
            . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . e($title) . '</title>'
            . '<link rel="stylesheet" href="' . e($this->assetUrl('css/simple-view.css')) . '">'
            . '<script>try{var s=parseFloat(localStorage.getItem("simple-view-font")||"0");document.documentElement.style.fontSize=(100+s*12.5)+"%"}catch(e){}</script>'
            . '</head><body>'
            . '<header class="top"><nav>'
            . '<a class="button" href="' . e($home) . '">' . I18N::translate('Home') . '</a>'
            . '<button type="button" class="button" data-back="' . e($home) . '">' . I18N::translate('Back') . '</button>'
            . '</nav><div class="font-size" role="group" aria-label="' . e(I18N::translate('Text size')) . '">'
            . '<button type="button" class="button" data-font="-1" aria-label="' . e(I18N::translate('Smaller text')) . '">A−</button>'
            . '<button type="button" class="button" data-font="1" aria-label="' . e(I18N::translate('Larger text')) . '">A+</button>'
            . '</div></header>'
            . '<main>' . $content . '</main>'
            . '<footer><a href="' . e($full_version_url) . '">' . I18N::translate('Full version of the site') . '</a>'
            . '<form method="post" action="' . e(route(Logout::class)) . '">'
            . '<input type="hidden" name="_csrf" value="' . e(Session::getCsrfToken()) . '">'
            . '<button type="submit" class="link">' . I18N::translate('Sign out') . '</button></form></footer>'
            . '<dialog class="viewer"><div class="viewer-bar"><span>' . I18N::translate('Tap the image to zoom in or out.') . '</span>'
            . '<button type="button" class="button close">' . I18N::translate('Close') . '</button></div>'
            . '<div class="viewer-image"><img alt=""></div></dialog>'
            . '<script src="' . e($this->assetUrl('js/simple-view.js')) . '"></script>'
            . '</body></html>';

        return response($html);
    }

    /**
     * @return array<string,string>
     */
    public function customTranslations(string $language): array
    {
        if (!str_starts_with($language, 'pt')) {
            return [];
        }

        return [
            'Simple view'                => 'Modo simples',
            'A large-print view of the family tree, with big buttons and no menus, for people who find the full site confusing.'
                                         => 'Uma forma de ver a árvore com letras e botões grandes e sem menus, para quem acha o site completo confuso.',
            'Find a person'              => 'Procurar uma pessoa',
            'Type a name'                => 'Digite um nome',
            'Search'                     => 'Procurar',
            'No one was found with this name. Try typing only a first name or only a surname.'
                                         => 'Ninguém foi encontrado com esse nome. Tente digitar só o primeiro nome ou só o sobrenome.',
            'People found'               => 'Pessoas encontradas',
            'Start here'                 => 'Comece por aqui',
            'Tap a name to see that person, their family and their documents.'
                                         => 'Toque em um nome para ver a pessoa, a família e os documentos dela.',
            'Life events'                => 'Fatos da vida',
            'Parents'                    => 'Pais',
            'Brothers and sisters'       => 'Irmãos',
            'Spouses and children'       => 'Casamentos e filhos',
            'Children'                   => 'Filhos',
            'Documents'                  => 'Documentos',
            'Tap a document to see it full size.' => 'Toque em um documento para vê-lo em tamanho grande.',
            'Father'                     => 'Pai',
            'Mother'                     => 'Mãe',
            'Parent'                     => 'Pai ou mãe',
            'Brother'                    => 'Irmão',
            'Sister'                     => 'Irmã',
            'Sibling'                    => 'Irmão ou irmã',
            'Husband'                    => 'Marido',
            'Wife'                       => 'Esposa',
            'Spouse'                     => 'Cônjuge',
            'Son'                        => 'Filho',
            'Daughter'                   => 'Filha',
            'Child'                      => 'Filho ou filha',
            'Home'                       => 'Início',
            'Back'                       => 'Voltar',
            'Text size'                  => 'Tamanho da letra',
            'Smaller text'               => 'Letra menor',
            'Larger text'                => 'Letra maior',
            'Full version of the site'   => 'Versão completa do site',
            'Sign out'                   => 'Sair',
            'Tap the image to zoom in or out.' => 'Toque na imagem para aproximar ou afastar.',
            'Close'                      => 'Fechar',
            'Yes'                        => 'Sim',
            'Family tree of %s'          => 'Árvore de %s',
            'Tap a person to place them at the start of the tree.'
                                         => 'Toque em uma pessoa para colocá-la no começo da árvore.',
            'See details and documents'  => 'Ver detalhes e documentos',
            'See in the family tree'     => 'Ver na árvore',
            'Not recorded'               => 'Não registrado',
            'Grandfather'                => 'Avô',
            'Grandmother'                => 'Avó',
            'Grandparent'                => 'Avô ou avó',
            'Great-grandfather'          => 'Bisavô',
            'Great-grandmother'          => 'Bisavó',
            'Great-grandparent'          => 'Bisavô ou bisavó',
        ];
    }
}
