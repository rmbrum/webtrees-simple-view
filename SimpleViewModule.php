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
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Http\Middleware\AuthMember;
use Fisharebest\Webtrees\Http\Middleware\AuthNotRobot;
use Fisharebest\Webtrees\Http\RequestHandlers\Logout;
use Fisharebest\Webtrees\Http\RequestHandlers\TreePage;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\MediaFile;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleMenuInterface;
use Fisharebest\Webtrees\Module\ModuleMenuTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\LinkedRecordService;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use League\Flysystem\FilesystemException;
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

    private const string ROUTE_PREVIEW = 'simple-view-preview';

    // Pictures of the first page of PDF files, made outside webtrees: <media folder>/previas/<file>.jpg
    private const string PREVIEW_FOLDER = 'previas/';

    // Media types shown as "Photos and memories", apart from the documents (GEDCOM SOUR/MEDI TYPE values).
    private const array MEMORY_TYPES = ['photo', 'painting', 'audio', 'video'];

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
        return '0.6.0';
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

        $map->get(self::ROUTE_PREVIEW, '/tree/{tree}/simple-preview/{xref}/{fact_id}', $this)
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

        if ($route === self::ROUTE_PREVIEW) {
            return $this->previewResponse($tree, Validator::attributes($request)->isXref()->string('xref'), Validator::attributes($request)->string('fact_id'));
        }

        if ($route === self::ROUTE_PERSON || $route === self::ROUTE_TREE) {
            $xref       = Validator::attributes($request)->isXref()->string('xref');
            $individual = Registry::individualFactory()->make($xref, $tree);
            $individual = Auth::checkIndividualAccess($individual, false, true);
            $content    = $route === self::ROUTE_TREE ? $this->treePage($individual) : $this->personPage($individual);

            return $this->page($tree, $this->plain($individual->fullName()), $content, $individual->url());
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
     * Images and PDF files linked to the person: inside source citations ("2 OBJE" under a SOUR)
     * and directly ("1 OBJE"). Each is shown once, with the citation text as its caption.
     * Photos (see MEMORY_TYPES) go in a section of their own, before the documents.
     */
    private function documentsSection(Individual $individual): string
    {
        $tree      = $individual->tree();
        $documents = [];

        foreach ($individual->facts([], true) as $fact) {
            $context = in_array($this->tag($fact), ['SOUR', 'OBJE'], true) ? '' : $this->plain($fact->label());

            foreach ($this->citations($fact->gedcom()) as $citation) {
                $source       = $citation['source'] === '' ? null : Registry::sourceFactory()->make($citation['source'], $tree);
                $source_title = $source !== null && $source->canShow() ? $this->plain($source->fullName()) : '';
                $notes        = $this->resolveNotes($citation['notes'], $tree);

                foreach ($citation['media'] as $media_xref) {
                    $documents[$media_xref] ??= ['context' => [], 'source' => $source_title, 'page' => '', 'text' => '', 'notes' => []];
                    $document = &$documents[$media_xref];
                    if ($context !== '' && !in_array($context, $document['context'], true)) {
                        $document['context'][] = $context;
                    }
                    if ($document['page'] === '') {
                        $document['page'] = $citation['page'];
                    }
                    if ($document['text'] === '') {
                        $document['text'] = $citation['text'];
                    }
                    foreach ($notes as $note) {
                        if (!in_array($note, $document['notes'], true)) {
                            $document['notes'][] = $note;
                        }
                    }
                    unset($document);
                }
            }
        }

        $items    = '';
        $memories = '';
        foreach ($documents as $media_xref => $info) {
            $media = Registry::mediaFactory()->make((string) $media_xref, $tree);
            if ($media === null || !$media->canShow()) {
                continue;
            }

            // Images first; otherwise a PDF (a certificate kept by the family), shown in the viewer as well.
            $file = $media->firstImageFile() ?? $media->mediaFiles()
                ->first(static fn (MediaFile $file): bool => !$file->isExternal() && $file->mimeType() === 'application/pdf');
            if ($file === null) {
                continue;
            }
            $is_pdf    = !$file->isImage();
            $is_memory = !$is_pdf && in_array(strtolower($file->type()), self::MEMORY_TYPES, true);

            if ($is_memory) {
                // A photo: its own title, not the source it came with.
                $title   = $this->plain($media->fullName());
                $caption = '<strong>' . e($title) . '</strong>';
                if ($info['context'] !== []) {
                    $caption .= '<span>' . e(implode(', ', $info['context'])) . '</span>';
                }
            } else {
                $title   = $info['source'] !== '' ? $info['source'] : $this->plain($media->fullName());
                $caption = '<strong>' . e(implode(', ', $info['context']) ?: $title) . '</strong>';
                if ($info['context'] !== [] && $title !== '') {
                    $caption .= '<span>' . e($title) . '</span>';
                }
                if ($info['page'] !== '') {
                    $caption .= '<span>' . e($info['page']) . '</span>';
                }
            }

            $figure  = '';

            $full    = $file->downloadUrl('inline');
            $preview = $is_pdf ? $this->previewUrl($file) : '';
            if ($preview !== '') {
                $figure .= '<figure class="doc"><a href="' . e($full) . '" data-viewer="pdf" class="pdf" aria-label="' . e($title) . '">';
                $figure .= '<img src="' . e($preview) . '" alt="' . e($title) . '" loading="lazy"><span class="pdf-badge">PDF</span>';
            } elseif ($is_pdf) {
                $figure .= '<figure class="doc"><a href="' . e($full) . '" data-viewer="pdf" class="pdf" aria-label="' . e($title) . '">';
                $figure .= '<span class="pdf-card"><span class="pdf-label">PDF</span><span>' . I18N::translate('Open the document') . '</span></span>';
            } else {
                $figure .= '<figure class="doc' . ($is_memory ? ' memory' : '') . '"><a href="' . e($full) . '" data-viewer>';
                $figure .= '<img src="' . e($file->imageUrl(480, 640, 'contain')) . '" alt="' . e($title) . '" loading="lazy">';
            }
            $figure .= '</a><figcaption>' . $caption . '</figcaption>' . $this->documentExtras($info['text'], $info['notes']) . '</figure>';

            if ($is_memory) {
                $memories .= $figure;
            } else {
                $items .= $figure;
            }
        }

        $html = '';
        if ($memories !== '') {
            $html .= '<section id="memories"><h2>' . I18N::translate('Photos and memories') . '</h2>'
                . '<p class="hint">' . I18N::translate('Tap a photo to see it full size.') . '</p>'
                . '<div class="docs">' . $memories . '</div></section>';
        }
        if ($items !== '') {
            $html .= '<section id="documents"><h2>' . I18N::translate('Documents') . '</h2>'
                . '<p class="hint">' . I18N::translate('Tap a document to see it full size.') . '</p>'
                . '<div class="docs">' . $items . '</div></section>';
        }

        return $html;
    }

    /**
     * The transcription (citation DATA/TEXT), the FamilySearch index and any other notes,
     * each in a section that opens on request.
     *
     * @param array<string> $notes
     */
    private function documentExtras(string $text, array $notes): string
    {
        $about   = '';
        $indexed = '';
        $other   = '';

        foreach ($notes as $note) {
            $lines = explode("\n", $note);
            $first = trim($lines[0]);

            if (preg_match('/^(Dados indexados do FamilySearch|FamilySearch index)\b/iu', $first) === 1) {
                $indexed .= $this->indexedData(array_slice($lines, 1));
            } elseif (preg_match('/^(Transcrição|Transcription)\s*:/iu', $first) === 1 && count($lines) === 1) {
                $about .= '<p class="about">' . e($first) . '</p>';
            } else {
                $other .= '<p>' . nl2br(e($note), false) . '</p>';
            }
        }

        $html = '';
        if ($text !== '') {
            $html .= '<details class="extra"><summary>' . I18N::translate('Read the transcription') . '</summary>'
                . '<div class="extra-body transcription"><blockquote>' . nl2br(e($text), false) . '</blockquote>' . $about . '</div></details>';
        }
        if ($indexed !== '') {
            $html .= '<details class="extra"><summary>' . I18N::translate('FamilySearch index') . '</summary>'
                . '<div class="extra-body"><dl class="indexed">' . $indexed . '</dl></div></details>';
        }
        if ($other !== '') {
            $html .= '<details class="extra"><summary>' . I18N::translate('Notes') . '</summary><div class="extra-body">' . $other . '</div></details>';
        }

        return $html === '' ? '' : '<div class="extras">' . $html . '</div>';
    }

    /**
     * Lines such as "Nome: Maria da Silva" become a two-column list; web addresses become links.
     *
     * @param array<string> $lines
     */
    private function indexedData(array $lines): string
    {
        $html = '';

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            [$label, $value] = str_contains($line, ': ') ? explode(': ', $line, 2) : ['', $line];

            if (preg_match('~^https?://\S+$~', $value) === 1) {
                $value_html = '<a href="' . e($value) . '" target="_blank" rel="noopener noreferrer">' . e($value) . '</a>';
            } else {
                $value_html = e($value);
            }

            $html .= '<div><dt>' . e($label) . '</dt><dd>' . $value_html . '</dd></div>';
        }

        return $html;
    }

    /**
     * Inline notes are kept as they are; shared notes ("NOTE @N1@") are read from their record.
     *
     * @param array<string> $notes
     *
     * @return array<string>
     */
    private function resolveNotes(array $notes, Tree $tree): array
    {
        $resolved = [];

        foreach ($notes as $note) {
            if (preg_match('/^@([^@]+)@$/', $note, $match) === 1) {
                $record = Registry::noteFactory()->make($match[1], $tree);
                if ($record !== null && $record->canShow()) {
                    $resolved[] = $record->getNote();
                }
            } elseif ($note !== '') {
                $resolved[] = $note;
            }
        }

        return $resolved;
    }

    /**
     * @return array<array{source:string,page:string,media:array<string>,text:string,notes:array<string>}>
     */
    private function citations(string $gedcom): array
    {
        $lines     = explode("\n", $gedcom);
        $citations = [];
        $count     = count($lines);

        for ($i = 0; $i < $count; $i++) {
            if (preg_match('/^(\d+) OBJE @([^@]+)@$/', $lines[$i], $match) && ($i === 0 || !$this->insideCitation($lines, $i))) {
                $citations[] = ['source' => '', 'page' => '', 'media' => [$match[2]], 'text' => '', 'notes' => []];
                continue;
            }

            if (!preg_match('/^(\d+) SOUR @([^@]+)@$/', $lines[$i], $match)) {
                continue;
            }

            $level    = (int) $match[1];
            $citation = ['source' => $match[2], 'page' => '', 'media' => [], 'text' => '', 'notes' => []];

            for ($j = $i + 1; $j < $count && (int) $lines[$j] > $level; $j++) {
                if (preg_match('/^' . ($level + 1) . ' PAGE (.*)$/', $lines[$j], $m)) {
                    $citation['page'] = str_replace("\n", ' ', $this->value($lines, $j, $m[1]));
                } elseif (preg_match('/^' . ($level + 1) . ' OBJE @([^@]+)@$/', $lines[$j], $m)) {
                    $citation['media'][] = $m[1];
                } elseif (preg_match('/^' . ($level + 2) . ' TEXT ?(.*)$/', $lines[$j], $m) && preg_match('/^' . ($level + 1) . ' DATA/', $this->parentLine($lines, $j)) === 1) {
                    $citation['text'] = trim($citation['text'] . "\n\n" . $this->value($lines, $j, $m[1]));
                } elseif (preg_match('/^' . ($level + 1) . ' NOTE ?(.*)$/', $lines[$j], $m)) {
                    $citation['notes'][] = $this->value($lines, $j, $m[1]);
                }
            }

            if ($citation['media'] !== []) {
                $citations[] = $citation;
            }
        }

        return $citations;
    }

    /**
     * A GEDCOM value with its CONC (join) and CONT (new line) continuation lines.
     *
     * @param array<string> $lines
     */
    private function value(array $lines, int $index, string $first): string
    {
        $level = (int) $lines[$index] + 1;
        $value = $first;

        for ($k = $index + 1; isset($lines[$k]) && preg_match('/^' . $level . ' (CONC|CONT) ?(.*)$/', $lines[$k], $c) === 1; $k++) {
            $value .= ($c[1] === 'CONT' ? "\n" : '') . $c[2];
        }

        return $value;
    }

    /**
     * @param array<string> $lines
     */
    private function parentLine(array $lines, int $index): string
    {
        $level = (int) $lines[$index];

        for ($i = $index - 1; $i >= 0; $i--) {
            if ((int) $lines[$i] < $level) {
                return $lines[$i];
            }
        }

        return '';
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

    /**
     * The picture of a PDF's first page, if one was made (see scripts/previas_pdf.ps1 in the README).
     */
    private function previewUrl(MediaFile $file): string
    {
        try {
            $filesystem = $file->media()->tree()->mediaFilesystem();
            $path       = self::PREVIEW_FOLDER . $file->filename() . '.jpg';
            if (!$filesystem->fileExists($path)) {
                return '';
            }
            $version = (string) $filesystem->lastModified($path);
        } catch (FilesystemException) {
            return '';
        }

        return route(self::ROUTE_PREVIEW, [
            'tree'    => $file->media()->tree()->name(),
            'xref'    => $file->media()->xref(),
            'fact_id' => $file->factId(),
            'v'       => $version,
        ]);
    }

    /**
     * Send the preview picture, with the same access check as the document itself.
     */
    private function previewResponse(Tree $tree, string $xref, string $fact_id): ResponseInterface
    {
        $media = Auth::checkMediaAccess(Registry::mediaFactory()->make($xref, $tree));
        $file  = $media->mediaFiles()->first(static fn (MediaFile $file): bool => $file->factId() === $fact_id);
        if (!$file instanceof MediaFile || $file->isExternal()) {
            throw new HttpNotFoundException();
        }

        try {
            $picture = $tree->mediaFilesystem()->read(self::PREVIEW_FOLDER . $file->filename() . '.jpg');
        } catch (FilesystemException) {
            throw new HttpNotFoundException();
        }

        return response($picture, 200, [
            'content-type'  => 'image/jpeg',
            'cache-control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Plain text from webtrees HTML (names and titles come escaped), to be escaped once more with e().
     */
    private function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function avatar(Individual $individual): string
    {
        $words    = preg_split('/\s+/u', trim($this->plain($individual->fullName()))) ?: [];
        $words    = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^\p{L}/u', $word) === 1));
        $initials = '';
        if ($words !== []) {
            $initials = mb_substr($words[0], 0, 1);
            if (count($words) > 1) {
                $initials .= mb_substr(end($words), 0, 1);
            }
        }

        // A portrait: the first image linked to the person (level 1 OBJE) and to nobody else, so that a group
        // photo is not cut down to one face. Otherwise the initials.
        $links = Registry::container()->get(LinkedRecordService::class);
        $photo = $individual->facts(['OBJE'])
            ->map(static fn (Fact $fact) => $fact->target())
            ->filter(static fn ($media): bool => $media instanceof Media && $media->canShow() && $links->linkedIndividuals($media, 'OBJE')->count() === 1)
            ->map(static fn (Media $media): MediaFile|null => $media->firstImageFile())
            ->filter()
            ->first();
        if ($photo instanceof MediaFile) {
            return '<span class="avatar photo sex-' . e(strtolower($individual->sex())) . '" aria-hidden="true">'
                . '<img src="' . e($photo->imageUrl(200, 200, 'crop')) . '" alt="" loading="lazy"></span>';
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
            . '<dialog class="viewer"><div class="viewer-bar"><span class="viewer-hint">' . I18N::translate('Tap the image to zoom in or out.') . '</span>'
            . '<span class="viewer-buttons"><a class="button open-pdf" target="_blank" rel="noopener" hidden>' . I18N::translate('Open in a new tab') . '</a><button type="button" class="button toggle-text" hidden data-show="' . e(I18N::translate('Show the transcription')) . '" data-hide="' . e(I18N::translate('Hide the transcription')) . '"></button>'
            . '<button type="button" class="button close">' . I18N::translate('Close') . '</button></span></div>'
            . '<div class="viewer-body"><div class="viewer-image"><img alt=""><iframe class="viewer-pdf" title="PDF" hidden></iframe></div>'
            . '<aside class="viewer-text" hidden><h2>' . I18N::translate('Transcription') . '</h2><div></div></aside></div></dialog>'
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
            'Open the document'          => 'Abrir o documento',
            'Photos and memories'        => 'Fotos e lembranças',
            'Tap a photo to see it full size.' => 'Toque em uma foto para vê-la em tamanho grande.',
            'Open in a new tab'          => 'Abrir em outra aba',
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
            'Read the transcription'     => 'Ler a transcrição',
            'FamilySearch index'         => 'Dados indexados do FamilySearch',
            'Notes'                      => 'Observações',
            'Transcription'              => 'Transcrição',
            'Show the transcription'     => 'Mostrar a transcrição',
            'Hide the transcription'     => 'Esconder a transcrição',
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
