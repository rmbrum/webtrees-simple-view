# Simple view for webtrees / Modo simples para o webtrees

A read-only, large-print view of a [webtrees](https://webtrees.net) family tree, made for people
who find the full site confusing: big text and buttons, no menus, one page per person.

Uma forma de ver a árvore do [webtrees](https://webtrees.net) com letras e botões grandes e sem menus,
pensada para quem acha o site completo confuso, como pessoas idosas.

## What it shows / O que mostra

- **Home:** one search box and a "start here" person (the user's own person, or the tree's default person).
- **Person page:** name and dates, life events, parents, brothers and sisters, spouses and children as big cards,
  and the person's documents (images or PDF files linked to the person or to their source citations) with the citation text.
  A portrait (the first image linked to the person with a level 1 `OBJE` and to nobody else) replaces the initials;
  photos (`TYPE` photo, painting, audio, video) are listed as "Photos and memories", apart from the documents.
- **Family tree:** the person on the left and their parents, grandparents and great-grandparents to the right,
  joined by lines, with spouses and children below. Tap anyone to move them to the start of the tree;
  an arrow marks people with more ancestors. Phones show two generations, tablets three, computers four.
- **Document viewer:** full screen, tap to zoom in and out, a big "Close" button.
  When the document has a transcription, it is shown beside the image (below it on phones).
  A PDF opens in the browser's own reader inside the viewer, with an "Open in a new tab" button
  for phones that cannot show it there.
  A PDF's thumbnail is a picture of its first page when there is one at
  `<media folder>/previas/<file name>.jpg` (for `familia/Doc.pdf`: `previas/familia/Doc.pdf.jpg`);
  otherwise a "PDF" card. The module does not make these pictures: any tool can (on Windows, the
  `Windows.Data.Pdf` API renders a page without extra software). They are sent with the same access
  check as the document.
- **Transcriptions and index data:** under each document, buttons open
  - the transcription: the citation's `DATA` / `TEXT`;
  - the FamilySearch index: a citation `NOTE` whose first line is `Dados indexados do FamilySearch`
    (or `FamilySearch index`), followed by `Field: value` lines;
  - any other notes.

  A one-line citation `NOTE` starting with `Transcrição:` (or `Transcription:`) is shown as a remark under the text,
  for example how it was read and how sure the reading is.

  Example:

  ```
  2 SOUR @S1@
  3 PAGE Town, births; book A-1; page 10; entry 25
  3 DATA
  4 TEXT On the second day of January ...
  3 NOTE Transcription: automatic reading of the image; high confidence
  3 NOTE FamilySearch index
  4 CONT Record: https://www.familysearch.org/ark:/61903/1:1:XXXX-XXX
  4 CONT Name: ...
  3 OBJE @M1@
  ```
- **Text size:** A− and A+ buttons, remembered by the browser.
- Links to the full site and a "Sign out" button at the bottom.

Translations: English and Portuguese (Brazil).

## Privacy / Privacidade

Every page is built from webtrees' own objects, so webtrees' rules still apply:

- only signed-in members of the tree can open the pages (visitors are sent to the sign-in page);
- living people, private facts and media follow the tree's privacy settings;
- images are served by webtrees' own media routes.

The module has no settings, stores nothing and does not change the tree.

## Requirements / Requisitos

- webtrees 2.2 (tested with 2.2.6)
- PHP 8.3 or later

## Install / Instalação

1. Copy the `simple-view` folder into the `modules_v4` folder of your webtrees site.
2. It is enabled automatically. A "Simple view" item appears in the menu for signed-in members.
   Administrators can turn it off in *Control panel → Modules → Menus*.

The address of the home page is `…/index.php?route=/tree/<tree name>/simple`
(or `…/tree/<tree name>/simple` with pretty URLs). It is a good page to save as a bookmark
or a home-screen shortcut for older relatives.

## Known limitations / Limitações

- Read-only: editing is done in the full site.
- After signing in, webtrees opens "My page"; from there, use the "Simple view" menu item or the bookmark.
- A person with many documents shows them all on one page (thumbnails are created the first time, which can be slow).

## License / Licença

GNU General Public License, version 3 or later. See [LICENSE.md](LICENSE.md).
