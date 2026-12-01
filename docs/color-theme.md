# Working with color and themes

## Jump to:

- [Adding a new color value](#adding-a-new-color-value)
- [Adding a new component theme](#adding-a-new-component-theme)
- [Adding a new global theme](#adding-a-new-global-theme)
- [Two colour dials, two attributes](#two-colour-dials-two-attributes)
- [Working with themes in CSS](#working-with-themes-in-css)
- [The contrast gate](#the-contrast-gate)

---

## Adding a new color value

To add a new color value to the design system:

- **Step 1**: In the `tokens` repository ([github](https://github.com/yalesites-org/tokens))
  - open the `tokens/figma-export/tokens.json` file
  - Locate the `color` key which should look something like the following:

```
  "color": {
    "blue": {
      "yale": {
        "value": "#00356b",
        "type": "color"
      },
      "athens": {
        "value": "#3E75AD",
        "type": "color"
      },
      "whipple": {
        "value": "#779FB1",
        "type": "color"
      },
    },
    "basic": {
      "white": {
        "value": "#ffffff",
        "type": "color"
      },
      "black": {
        "value": "#000000",
        "type": "color"
      },
      "brown-gray": {
        "value": "#787069",
        "type": "color"
      }
    },
```

---

- **Step 2**: Add your new color value
  - for example, say you want to add the color brown (`#725811`)
  - After the `blue` or `basic` entry referenced above, you could add your entry for `brown`

```
    "brown": {
      "yale": {
        "value": "#725811",
        "type": "color"
      }
    }
```

---

- **Step 3**: Compile your changes
  - Following the [readme instructions in the Tokens repository](https://github.com/yalesites-org/tokens#developing-on-the-tokens-within-the-component-library)
  - In your terminal window, navigate to your tokens repository. This is mostly likely here: `yalesites-project/web/themes/contrib/atomic/_yale-packages/tokens`. If you haven't created a new branch in the tokens repository, create one now. e.g. `yalb-1234-add-brown-color`.
  - When you're ready to compile changes, run `npm run build`. Your changes should be compiled.
  ***
- **Step 4**: Commit your changes and open a pull request
  - Commit your changes with a message which follows our commit message convention: `feat:(yalb-1234) add brown yale value`
  - Push the new branch up to the tokens repository and open a new Pull Request
  - Once your change has been reviewed and approved, it can be merged in and a new tokens release will be created using github actions.

---

- **Step 5**: Using your new color token - updating to the latest tokens release
  - Once there is a new tokens release, the [component library](https://github.com/yalesites-org/component-library-twig) will need to update to the latest tokens release (`npm update @yalesites-org/tokens`), and then you can use the new color.
  - In the component library, after you've run the `npm update @yalesites-org/tokens` command, you can commit this change to the `package-lock.json` file. When you push the change to github and the pull request goes through the build process, the new color should be visible on the `colors` page: `/?path=/story/tokens-colors--colors`.
  - **Note:** you may need to login to [Netlify](https://app.netlify.com/) to clear the branch preview's cache. Token changes tend to get cached on Netlify.
  - Next, you may want to incorporate your new color value into a new global theme.

---

### Adding a new global theme

Global themes are visualized here: https://yalesites-org.github.io/component-library-twig/?path=/story/tokens-colors--global-theme-color-pairings

- **Step 1**: In the `tokens` repository ([github](https://github.com/yalesites-org/tokens))

  - Open the `tokens/tokens/base/color.yml` file
  - Locate the `global-themes` key which should look something like the following:

  ```
  global-themes:
  "one":
    label:
      value: "Old Blues"
    colors:
      slot-one:
        value: "{color.blue.yale.value}"
      slot-two:
        value: "{color.blue.athens.value}"
      slot-three:
        value: "{color.blue.whipple.value}"
      slot-four:
        value: "{color.blue.yarmouth.value}"
      slot-five:
        value: "{color.gray.hale.value}"
      slot-six:
        value: "{color.blue.yale.value}"
      slot-seven:
        value: "{color.gray.800.value}"
      slot-eight:
        value: "{color.basic.white.value}"
      slot-nine:
        value: "{color.gray.100.value}"
  ```

  - `slot-nine` is reserved for the secondary background variant in our global theme palettes. In the current implementation, ONHA uses `soft-oceanic` and the other themes use a neutral gray background. It is always paired with `slot-seven` as the foreground/text color — that pairing is contrast-safe (AA) across all 7 global themes; see the Storybook contrast matrix story (`?path=/docs/tokens-colors-contrast-matrix--docs`) rather than a hardcoded table here, since it recomputes live from `tokens.json`.
  - Layout Section's "Component theme" picker exposes this as option `'five'` (labeled "Five" in the admin UI) — Sections now offer six options, matching every block-level component picker (#1518; see `ColorTokenResolver::getColorStylesForEntity()`'s `layout_section` case). Don't be misled by the option label: `'five'` resolves to `slot-nine`, not `slot-five`.
  - **Layout Builder Sections** expose the "Component theme" picker on any layout in `ys_layouts.layouts.yml` whose `class` is (or extends) `\Drupal\ys_layouts\Plugin\Layout\YSLayoutOptions`: Two Column (50/50), Two Column (70/30), and Three Column (33/33/33). **One column** (`layout_onecol`) also has it, but it's a core `layout_discovery` plugin rather than one `ys_layouts` declares, so its class is attached at runtime via `ys_layouts_layout_alter()` (`\Drupal\ys_layouts\Plugin\Layout\YSLayoutOneColumn`) instead of the YAML `class` key. **Three of the four render through `@organisms/layout/layout` (`yds-layout.twig`)**, which is the place the section signature is emitted:

    ```html
    <div
      class="yds-layout layout"
      data-section-theme="X"
      data-component-layout="Y"
      …
    ></div>
    ```

    **One column is the exception.** `atomic/templates/layouts/layout--onecol.html.twig` sets `yds-layout` and the section attributes itself, via `attributes.setAttribute()`, rather than embedding the organism — it needs the section wrapper to appear even when the section holds no blocks. So there are two emitters, and a change to the section signature has to be made in both. That template's docblock says so at the point of the change.

    `data-section-theme` is **not** `data-component-theme`. See "Two colour dials, two attributes" below — they used to be one attribute and that was a bug.

    where `X` is the section colour and `Y` is the layout (`one-column`, `seventy-thirty`, `fifty-fifty`, `thirty-thirty-thirty`). **Adding a new section type — a 30/70, say — means adding a `component__layout` value and its flex-basis rules in `_yds-layout.scss`, not a new template.** Nothing else should hand-roll those classes or data attributes.

    Two details are specific to One column, because it is a single-region layout and it is the generic main-content section every page gets:

    - The organism skips its `.yds-layout__inner` flex row and `.yds-layout__primary` column for a single region — there is no row of columns to lay out, and `__inner`'s `> * > * { max-width: 100% }` would stop the full-bleed components a One column section is expected to host from breaking out. A themed section's vertical padding therefore comes from a small scoped rule in `ys_layouts/layouts/onecol/onecol.css` rather than from `__inner`.
    - **An unthemed One column section carries no section markup at all.** `layout--onecol.html.twig` puts both the `yds-layout` class and the section attributes inside `{% if theme != 'default' %}`, so a section left on "Default - White" renders `<div class="layout layout--onecol">` — no `yds-layout`, no `data-section-theme`, no `data-component-layout`. (Verified against a rendered page, not inferred.) Two consequences worth knowing before you rely on the other direction:
      - Nothing needs excluding from the `[data-section-theme='default']` section-margin rule on One column's behalf, and `_yds-layout.scss`'s `:not([data-component-layout='one-column'])` guard on that rule is therefore unreachable for a real One column section — only a Storybook fixture emits `data-component-layout="one-column"` alongside a `default` theme. The guard is kept because it becomes load-bearing the moment One column renders through the organism; it is not doing anything today. One column's page-level margins come from `.main-content > *:first-child` (`page-layouts.scss`) and `.main-content .layout.layout--onecol:last-of-type` (atomic's `layout-builder.css`).
      - Everything `--color-layout-border` feeds (the CTA atom's fill, the divider atom, tabs, pull-quote) is guarded on `[data-section-theme]:not([data-section-theme='default'])`, so an unthemed section picks up none of it — and for One column the attribute is absent entirely, which reaches the same result by a different route.

    One column also hides the inherited Divider checkbox: it has a single region, so there is nothing to divide. A 70/30 section suppresses the opt-in divider element too, because that layout already draws an always-on column separator as a border on `.yds-layout__secondary` and rendering both drew the line twice.

  - **Banner is not themed.** It's locked out of "Configure Section" for content editors, and where it isn't, its components (hero image/video) typically fill the section, so a background color would rarely be visible.
  - Add your new theme, following the same convention shown above. If there are `three` themes already entered, and yours would be number `four`, name it accordingly.
  - For example (say we wanted to use the new `brown` value we added above):

```
  "four":
    label:
      value: "New Browntownswick"
    colors:
      slot-one:
        value: "{color.blue.yale.value}"
      slot-two:
        value: "{color.blue.athens.value}"
      slot-three:
        value: "{color.brown.yale.value}"
      slot-four:
        value: "{color.green.overcast.value}"
      slot-five:
        value: "{color.blue.yorktown.value}"
      slot-six:
        value: "{color.blue.yale.value}"
      slot-seven:
        value: "{color.gray.800.value}"
      slot-eight:
        value: "{color.basic.white.value}"
      slot-nine:
        value: "{color.gray.100.value}"
```

- **Step 2**: Compile your changes
  - Following the [readme instructions in the Tokens repository](https://github.com/yalesites-org/tokens#developing-on-the-tokens-within-the-component-library)
  - In your terminal window, navigate to your tokens repository. This is mostly likely here: `yalesites-project/web/themes/contrib/atomic/_yale-packages/tokens`. If you haven't created a new branch do so now. e.g. `yalb-add-global-theme-four`.
  - When you're ready to compile changes, run `npm run build`. Your changes should be compiled.
  ***
- **Step 3**: Commit your changes and open a pull request
  - Commit your changes with a message which follows our commit message convention `feat:(yalb-1235) add global theme six`
  - Push the new branch up to the tokens repository and open a new Pull Request
  - Once your change is reviewed it will be merged in and a new tokens release will be created using github actions.

---

- **Step 4**: Using your new global theme
  - Once there is a new tokens release, the [component library](https://github.com/yalesites-org/component-library-twig) will need to be updated to use the latest tokens release (`npm update @yalesites-org/tokens`), and then you can use the new color.
  - Your new global theme should be ready to use.

---

- **Step 5**:
  - Unless you are adding a brand new `slot-NUMBER` value (e.g. `slot-four`) to the new global theme, the new theme will be included in every component context which iterates over the global theme token values.
  - If you have added a new `slot-NUMBER` then you'll need to add a new variable and map it accodingly to each component in which it is applicable.
  - `slot-nine` should be treated as a secondary background variant. Use it for palette-driven alternate light backgrounds rather than adding component-specific color bypasses.

---

**Step 6**:

- Review components that may use the new global theme and make sure colors have been mapped appropriately.

---

### Adding a new component theme

Adding a new component theme is similar to adding a new global theme. In addition to component themes, we also have separate files for specific component themes. Component themes live alongside global themes because they are used by more than one component.

Component themes are visualized here: https://yalesites-org.github.io/component-library-twig/?path=/story/tokens-colors--component-theme-color-pairings

**Component themes are used by the following components:**

- Action Banner (`component-library-twig/components/02-molecules/banner/action/yds-action-banner.twig`)
- Button CTA (`component-library-twig/components/01-atoms/controls/cta/yds-cta.twig`)
- Grand Hero Banner (`component-library-twig/components/02-molecules/banner/grand-hero/yds-grand-hero.twig`)
- Callouts (`component-library-twig/components/02-molecules/callout/yds-callout.twig`)
- Pull Quotes (`component-library-twig/components/02-molecules/pull-quote/yds-pull-quote.twig`)
- Quick Links (`component-library-twig/components/02-molecules/quick-links/yds-quick-links.twig`)
- Tabs (`component-library-twig/components/02-molecules/tabs/yds-tabs.twig`)

The purpose in registering these component themes is to establish default values from which a global theme will be iterated over to apply color slots, changing color values depending on the active global theme.

**Note:**
There are specific component theme files for the following components:

**atoms**

- `tokens/atoms/links.yml` - are used to define default link color value variables and those variables are overridden by global or component themes.

**molecules**

- `tokens/molecules/alert.yml` - uses component-specific `alert` themes

**organisms**

- `tokens/organisms/primary-nav.yml` - these themes are only applicable to typography, not color themes
- `tokens/organisms/site-footer.yml` - uses component-specific `site-footer` themes which leverage `global-themes`
- `tokens/organisms/site-header.yml` - uses component-specific `site-header` themes which leverage `global-themes`

The process of updating these, more specific, component themes is the same as what follows, below. The `site-footer` and `site-header` have 5 themes, which requires them to be organized separately from `component-themes`, which only have 3 themes defined. Both `site-footer` and `site-header` make use of the global theme color palettes in the same way in which our `component-themes` do.

- **Step 1**: In the `tokens` repository ([github](https://github.com/yalesites-org/tokens))
  - Open the `tokens/tokens/base/color.yml` file
  - Locate the `component-themes` key which should look something like the following:
  ```
  component-themes:
  "one":
    background:
      value: "{color.blue.yale.value}"
    text:
      value: "{color.basic.white.value}"
    heading:
      value: "{color.basic.white.value}"
    slot-one:
      value: "{color.blue.yale.value}"
    slot-two:
      value: "{color.blue.athens.value}"
    slot-three:
      value: "{color.blue.whipple.value}"
    slot-four:
      value: "{color.blue.yarmouth.value}"
    slot-five:
      value: "{color.gray.hale.value}"
    slot-six:
      value: "{color.blue.yale.value}"
    slot-seven:
      value: "{color.gray.800.value}"
    slot-eight:
      value: "{color.basic.white.value}"
  ```
  - Add your new theme following the same convention outlined here. If there are `three` themes already entered, and yours would be number `four`, name it accordingly.
  - For example (say we wanted to use the new `brown` value we added above):

```
  "four":
    background:
      value: "{color.blue.yale.value}"
    text:
      value: "{color.basic.white.value}"
    heading:
      value: "{color.basic.white.value}"
    slot-one:
      value: "{color.blue.yale.value}"
    slot-two:
      value: "{color.blue.athens.value}"
    slot-three:
      value: "{color.brown.yale.value}"
    slot-four:
      value: "{color.green.overcast.value}"
    slot-five:
      value: "{color.blue.yorktown.value}"
    slot-six:
      value: "{color.blue.yale.value}"
    slot-seven:
      value: "{color.gray.800.value}"
    slot-eight:
      value: "{color.basic.white.value}"
```

- **Step 2**: Compile your changes
  - Follow the [readme instructions in the Tokens repository](https://github.com/yalesites-org/tokens#developing-on-the-tokens-within-the-component-library)
  - In your terminal window, navigate to your tokens repository. This is mostly likely here: `yalesites-project/web/themes/contrib/atomic/_yale-packages/tokens`. If you haven't created a new branch do so now. e.g. `yalb-add-component-theme-four` or `yalb-ticketNUMXXX`.
  - When you're ready to compile changes, run `npm run build`. Your changes should be compiled and you should see new files output to the `/build` directory.
  ***
- **Step 3**: Commit your changes and open a pull request
  - Commit your changes with a message which follows our commit message convention `feat:(yalb-1236) add component theme four`
  - Push the new branch up to the tokens repository and open a new Pull Request
  - Once your change is reviewed it will be merged in and a new tokens release will be created using github actions.

---

- **Step 4**: Using your new component theme
  - Once there is a new tokens release, the [component library](https://github.com/yalesites-org/component-library-twig) will need to update to the latest tokens release (`npm update @yalesites-org/tokens`), and then you can use the new color.
  - Your new global theme should be ready to use.

---

- **Step 5**: Mapping component variables to global theme variables (`slots`)

  - With your new component theme in place, you can assign your component theme variables.
  - For example, if you were to add a new component theme called `four` and add it to the `atomic/_yale-packages/component-library-twig/components/02-molecules/callout/_yds-callout.scss` file, it might look something like this:

  ```
  &[data-component-theme='four'] {
    --color-callouts-background: var(--color-slot-five); // what global color slot should the background color map to?
    --color-text-shadow: var(--color-slot-one); // this should be set to the same slot as --color-cta-secondary
    --color-action: var(--color-basic-white); // if the background is dark, this is likely `white`
    --color-cta-secondary: var(--color-slot-one);
    --color-text: var(--color-basic-white); // if the background is dark, this is likely `white`
    --color-heading: var(--color-basic-white); // if the background is dark, this is likely `white`
  }
  ```

  - Because not every component makes use of a global-theme, and each component theme applies global-theme colors in different ways, this manual step is required to map component-specific variables to a `--color-slot` variable.

  ***

### Two colour dials, two attributes

There are two colour dials on a YaleSites page, and they are **different mappings of the same
option names**. Section option `two` is `slot-four`; block option `two` is a different slot
entirely. Each has its own attribute:

| Dial        | Attribute              | Emitted by                                                                           | Mapped in                                                                                             |
| ----------- | ---------------------- | ------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------- |
| **Block**   | `data-component-theme` | each component's own `.twig` (`callout__background_color`, `tabs__theme`, …)         | `00-tokens/colors/_color-component-themes.scss`, from the `component-themes` token layer              |
| **Section** | `data-section-theme`   | `03-organisms/layout/layout/yds-layout.twig` and atomic's `layout--onecol.html.twig` | `03-organisms/layout/layout/_yds-layout.scss`, from `--color-layout-theme` / `--color-layout-content` |

Until YaleSites-Internal#1630 both were spelled `data-component-theme`, and because the block
rule's selector is a bare `[data-component-theme='…']`, it also landed on the **section** wrapper —
handing the section a `--color-background` / `--color-text` pair from a mapping that had nothing to
do with the colour the section actually painted. On section theme two that meant white text on a
near-white background in all seven global themes (1.07:1 to 1.91:1). One attribute carrying two
mappings is why no colour reset could be correct for both.

Two rules follow from the split:

- **Never add `[data-section-theme]` to `_color-component-themes.scss`.** Section colours belong in
  `_yds-layout.scss`, derived from `--color-layout-*`.
- **A selector that reaches _into_ a section from outside it** — the
  `.yds-layout[data-section-theme] …` shape — must use the section attribute. These silently stop
  matching if they use the wrong one: the page still builds and lints clean, the colour just
  reverts. `component-library-twig`'s
  `components/03-organisms/layout/layout/section-dial-split.test.mjs` fails that repo's unit suite
  if any `.yds-layout…[data-component-theme…]` selector reappears — but **it only walks
  `component-library-twig/components/`.** Two hand-written stylesheets carry the same shape and are
  outside its reach, so check them by hand: `atomic/css/layout-builder.css` (atomic has no test
  runner at all) and `web/profiles/custom/yalesites_profile/modules/custom/ys_themes/css/ys-themes.css`.

When a rule is genuinely about _either_ surface being dark — `<code>`'s border, a required-field
marker — name both attributes explicitly (`:is([data-component-theme='one'],
[data-section-theme='one'])`). Specificity is unchanged, because `:is()` takes the weight of its
heaviest argument and both are single attribute selectors.

### The surface contract

> **Where the implementation lives.** Every file, mixin, npm script and JavaScript constant
> named in this section belongs to **`component-library-twig`**, not to this repository —
> including `_surface-contract.scss` and its `publish-surface` mixin, `surface-contract.mjs`,
> `surface-contract-baseline.json`, `section-background-contrast.test.mjs`,
> `META_CHIP_SURFACES`, `SECTION_SURFACE_CONSUMERS`, `npm run contrast:surfaces`, and the
> `_yds-callout.scss` / `_yds-cta.scss` references below. Nothing checks any of those names from
> here: this is prose in one repo describing code in another. Several of them are
> _instructions_ — "use the shared mixin", "register it in `META_CHIP_SURFACES`", "register any
> new consumer in `SECTION_SURFACE_CONSUMERS`" — so a name that has moved sends the next person
> to edit something that is no longer there. **If a name here no longer resolves,
> `component-library-twig` is authoritative — go read it and correct this document**, rather
> than assuming the code is wrong.

The two dials above answer "what colour is this thing". They do not answer the question that
actually breaks pages: **when a block sits inside a section, whose foreground do the things
inside the block use?**

Before YaleSites-Internal#1631 the answer was "whichever one happens to be nearest in the
inheritance chain", and that is frequently the wrong one. A section publishes a foreground for
the background _it_ painted. A block nested inside then paints its own background and says
nothing — so everything inside the block goes on reading the _section's_ foreground, against the
background the _block_ just painted. Neither palette is wrong on its own; the pairing that
reaches the screen is one nobody chose. Measured across every (global theme x section theme x
block theme) combination, 105 of 210 landed below 4.5:1.

The rule that closes it is one sentence:

> **If a component paints a background, it must publish the contract.**

"The contract" is three custom properties, published on the same element that paints:

| Property                     | Means                                       |
| ---------------------------- | ------------------------------------------- |
| `--color-section-background` | what this surface painted                   |
| `--color-section-foreground` | the approved foreground for that background |
| `--color-section-accent`     | the control/accent colour on this surface   |

Because a directly-matching declaration always beats an inherited one, re-declaring these at each
boundary genuinely stops the leak: a descendant resolves them from the nearest surface rather than
from one two containers away.

#### Publishing it

Use the shared mixin — do not hand-write the three declarations:

```scss
@each $theme, $value in $component-themes {
  &[data-component-theme='#{$theme}'] {
    --color-thing-background: var(--component-themes-#{$theme}-background);

    @include tokens.publish-surface(
      var(--color-thing-background),
      // what this block paints
      var(--color-text),
      // the foreground that goes with it
      var(--color-action) // the accent; defaults to the foreground
    );
  }
}
```

Two things about _where_ it goes are load-bearing:

- **Include it from each block that actually paints**, not once under a blanket
  `[data-component-theme]`. A theme value with no block of its own would leave the source
  property unset, which makes the declarations invalid at computed-value time and _strips_ the
  contract from everything inside — worse than never publishing it, because the enclosing
  surface's values stop being inherited too. Unthemed or unknown, doing nothing is the safe
  outcome. In practice that means the dial loop **and** any hand-written theme block the loop does
  not reach (theme `six` is not a `component-themes` key).
- **Never publish a background without an accent.** All three properties are emitted together and
  `$accent` defaults to `$foreground` precisely so this cannot be got wrong. `_yds-cta.scss` reads
  `--color-section-background` and `--color-section-accent` as a _matched pair_ — a filled
  button's label comes from one, the fill underneath it from the other. Publish only the
  background and the label comes from your block while the fill still comes from the section:
  measured, that puts 105 of 210 theme combinations below AA, worst case 1.03:1 — an invisible
  button label. Pass an explicit accent only when the component has a control colour of its own.

#### Publishing a fixed surface

Most surfaces paint a colour that moves with the dial, so the foreground they publish moves with
it too. A surface can also paint a **fixed** colour — and then the foreground it publishes has to
be fixed as well, because there is nothing for it to track. The meta chip/tag lists
(`.event-meta__event-types__type`, `.event-meta__event-topics__topic`,
`.publication-detail__taxonomy-list__item`) are the worked example: each paints a flat
`--color-gray-100` chip at no themed scope at all.

```scss
.event-meta__event-types__type {
  background-color: var(--color-gray-100);

  @include tokens.publish-surface(var(--color-gray-100), var(--color-gray-700));

  // A surface that paints its own background must also take back any link
  // role the enclosing section re-pointed for ITS background.
  --color-link-visited-base: var(--color-section-foreground);
  --color-link-visited-hover: var(--color-section-foreground);
}
```

Three things are easy to get wrong here:

- **Pick a foreground the surface already renders, not the most contrasty one.** These chips
  published `--color-gray-700` because `hsl(0, 0%, 29%)` is exactly what their anchors already
  resolved to on every light theme, so light and unthemed pages render byte-identically and only
  the failing combinations move. `--color-gray-800` would have measured better (15.03:1 against
  8.27:1) and silently restyled every chip on every unthemed page in the platform.
- **Publishing the contract is not enough on its own for link states.** `a:visited` and `a:hover`
  come from `plain-link` as pseudo-class rules on the anchor, and those outrank a plain `color:`
  on the same anchor. A dark themed section re-points `--color-link-visited-base` to the
  near-white `--color-link-visited-light` for copy drawn on the _section_ — inherited onto a chip
  that stayed near-white, that measured 1.32:1. Re-point the affected role **on the surface**, so
  the anchor's own pseudo-class rule resolves it from there. (`--color-link-hover` needs no such
  treatment today only because `plain-link` self-declares it on the anchor itself; if that
  self-declaration is ever removed, hover needs the same handling.)
- **The guardrail cannot see this shape, so pin it in a test.** `surface-contract.mjs` detects a
  background painted at a `[data-component-theme]` scope; a fixed background painted at no themed
  scope is its documented blind spot, because catching it generally would mean flagging every
  piece of flat chrome in the library. A fixed surface therefore does **not** appear in
  `npm run contrast:surfaces`'s `converted` count — register it in `META_CHIP_SURFACES` in
  `components/00-tokens/colors/section-background-contrast.test.mjs` instead, which asserts the
  wiring per chip and holds the measured ratios.

#### Consuming it

A component that paints _no_ background of its own but needs a colour the enclosing surface should
be able to set reads the contract with its previous colour as the fallback:

```scss
color: var(--color-section-foreground, var(--color-basic-brown-gray));
```

The fallback is what makes the change safe: where nothing publishes a contract, the component
renders exactly as it did before, so unthemed rendering is unchanged by construction. Reading
`var(--color-text)` is still correct for ordinary body copy — the block dial already re-points it
per surface. Reach for the contract when the value would otherwise be a **fixed** colour that
cannot follow the theme (that is also what the foreground-purity ratchet flags), or when it is a
role a surface should be able to override.

Register any new consumer in `SECTION_SURFACE_CONSUMERS` in
`components/00-tokens/colors/section-background-contrast.test.mjs`.

#### The guardrail

`components/00-tokens/colors/surface-contract.mjs` scans every component stylesheet for a
background painted at a themed scope and fails the build if it does not publish the contract.
Surfaces still to convert are listed in `surface-contract-baseline.json` under `pending`, each
with a reason and an owning ticket; like the other baselines in that directory it is a ratchet
that may only shrink, and adding an entry to turn a red build green is not a fix. A second
section, `out_of_scope`, holds site chrome that paints at a themed scope but cannot be placed
inside a themed section, so the leak is unreachable there — those entries carry the condition
that would move them back into `pending` instead of a ticket, and are kept out of the pending
count so the burn-down measures real contrast debt. The gate treats both alike. Print the current
state, with the pending count and how old the baseline is, with:

```sh
npm run contrast:surfaces
```

#### A note on the name

`--color-section-*` is deliberately not renamed to `--surface-*`. "Section" here means _any_
surface that paints itself; the outermost one just happens to be a Layout Builder section. The
name was already established by YaleSites-Internal#1613 and #1628 across dozens of consumers,
several test files and a stylelint rule, so introducing a second vocabulary for the same idea
would add a dialect rather than remove one.

---

### Working with themes in CSS

In each component that uses component themes and global themes, each theme should be iterated over so that each component can override its default values set in tokens. Rather, each component can get a new color-slot mapping from each global-theme.

The worked example below is the **block** dial (`_yds-callout.scss`), so every selector in it is
`data-component-theme`. The section dial's counterpart lives only in `_yds-layout.scss` and is not
something a component author writes.

#### Part one

For example, in our `_yds-callout.scss` file (https://github.com/yalesites-org/component-library-twig/blob/develop/components/02-molecules/callout/_yds-callout.scss), at the top we include our tokens and the map function. Then we set variables to out `component` and `global` theme objects.

```
@use '~@yalesites-org/tokens/build/scss/tokens' as sass-tokens;
@use '../../00-tokens/tokens';
@use '../../00-tokens/functions/map';
@use '../../01-atoms/atoms';

$component-callout-themes: map.deep-get(tokens.$tokens, 'component-themes');
$global-callout-themes: map.deep-get(tokens.$tokens, 'global-themes');
```

This sets us up to generate theme-based styles as programmatically as possible.

#### Part two

For the `.callouts` selector, we define default values based on each component themes. These defaults match component-theme option `one`. In case our themes don't use a global theme, we need color assignments so they render properly. These values directly map to their token-based values, as set in each component-theme.

We can also set any component-specific token-variables (such as `--color-callouts-background` and `--color-text-shadow`), aside from mapping color-slots:

```
  // Component themes defaults: iterate over each component theme to establish
  // default variables.
  @each $theme, $value in $component-callout-themes {
    &[data-component-theme='#{$theme}'] {
      --color-callouts-background: var(--component-themes-#{$theme}-background);
      --color-text-shadow: var(--component-themes-#{$theme}-background);
      --color-slot-one: var(--component-themes-#{$theme}-slot-one);
      --color-slot-two: var(--component-themes-#{$theme}-slot-two);
      --color-slot-three: var(--component-themes-#{$theme}-slot-three);
      --color-slot-four: var(--component-themes-#{$theme}-slot-four);
      --color-slot-five: var(--component-themes-#{$theme}-slot-five);
      --color-slot-six: var(--component-themes-#{$theme}-slot-six);
      --color-slot-seven: var(--component-themes-#{$theme}-slot-seven);
      --color-slot-eight: var(--component-themes-#{$theme}-slot-eight);
    }
  }
```

#### Part three

Next, we set the component-theme slot values, based on the global theme:

```
  // Global themes: set color slots for each theme
  // This establishes `--color-slot-` variables name-spaced to the selector
  // in which it is used. We can map component-level variables to global-level
  // `--color-slot-` variables.
  @each $globalTheme, $value in $global-callout-themes {
    [data-global-theme='#{$globalTheme}'] & {
      --color-slot-one: var(--global-themes-#{$globalTheme}-colors-slot-one);
      --color-slot-two: var(--global-themes-#{$globalTheme}-colors-slot-two);
      --color-slot-three: var(--global-themes-#{$globalTheme}-colors-slot-three);
      --color-slot-four: var(--global-themes-#{$globalTheme}-colors-slot-four);
      --color-slot-five: var(--global-themes-#{$globalTheme}-colors-slot-five);
      --color-slot-six: var(--global-themes-#{$globalTheme}-colors-slot-six);
      --color-slot-seven: var(--global-themes-#{$globalTheme}-colors-slot-seven);
      --color-slot-eight: var(--global-themes-#{$globalTheme}-colors-slot-eight);
      --color-slot-nine: var(--global-themes-#{$globalTheme}-colors-slot-nine);
    }
  }
```

---

#### Part four

Next, we assign component theme attributes to specific global-theme color-slot values:

```
  // Component theme overrides: set specific component theme overrides
  /// define component name spaced variables and map them to global theme slots.
  &[data-component-theme='one'] {
    --color-callouts-background: var(--color-slot-one);
    --color-text-shadow: var(--color-slot-one);
    --color-action: var(--color-basic-white);
    --color-action-secondary: var(--color-slot-one);
    --color-text: var(--color-basic-white);
    --color-heading: var(--color-basic-white);
  }

  &[data-component-theme='two'] {
    --color-callouts-background: var(--color-slot-four);
    --color-text-shadow: var(--color-slot-one);
    --color-action: var(--color-gray-800);
    --color-action-secondary: var(--color-basic-white);
    --color-text: var(--color-gray-800);
    --color-heading: var(--color-gray-800);
  }

  &[data-component-theme='three'] {
    --color-callouts-background: var(--color-slot-five);
    --color-text-shadow: var(--color-slot-one);
    --color-action: var(--color-basic-white);
    --color-action-secondary: var(--color-slot-one);
    --color-text: var(--color-basic-white);
    --color-heading: var(--color-basic-white);
  }
```

If the component paints a background, this is also where it publishes the surface contract — see [The surface contract](#the-surface-contract) above; the build fails if it does not.

Because every component theme assigns global theme color slots differently, some level of manual assignment is necessary. CSS variables should be created for any new component as name-spaced variables based on the component name. `--color-action` and `--color-action-secondary` come from the `component-library-twig/components/01-atoms/controls/cta/_yds-cta.scss` file. We re-assign them here.

---

#### Part five

Commit your changes and open a PR.

---

## The contrast gate

Adding a color, a component theme or a global theme is also a WCAG decision, and since YaleSites-Internal#1632 it is one the build checks rather than one a reviewer is expected to catch. Two checks run in `component-library-twig` as part of `npm run test`, so they gate every pull request in that repo:

- **The pairing gate** computes the WCAG 2.1 contrast ratio for every pairing the token structure declares — each surface's background against the foreground meant to sit on it — across all seven global themes, and fails below **4.5:1 for text** and **3:1 for non-text** (currently section borders). Surfaces are derived from the token package, so a theme you add here is checked automatically, with no gate change.
- **The foreground-purity ratchet** catches what the gate cannot see: a color hardcoded in foreground position, either as a literal (`color: #fff`) or as a raw palette token (`color: var(--color-gray-700)`). A palette token is a fixed swatch that cannot follow the theme, so it never enters a pairing and is never measured.

The practical consequence when following the steps above: the `background` / `text` / `heading` values you give a new component theme have to clear 4.5:1 against each other, and any slot you point a component's foreground at has to clear 4.5:1 against the background that component paints. If a new theme fails, the build tells you which pairing and by how much before the theme reaches a site.

Run them locally from a `component-library-twig` checkout:

```sh
npm run contrast:gate           # every declared pairing, with the report
npm run contrast:foregrounds    # hardcoded colors in foreground position
```

### Rendered evidence, when a token-only computation is not enough

Both checks above reason about the token structure. That is the right default, but it cannot
see a value that only resolves correctly by inheriting from an ancestor — which is exactly the
failure mode YaleSites-Internal#1614 hit, where a token-only computation reported a passing
pairing that the browser resolved to something else.

Where a finding needs proof from a real Drupal render rather than from the tokens, the captured
evidence and the method for reproducing it are no longer kept in a folder. The component library
removed `docs/review/1614-section-color/` (images and README) and they remain in its git history at
commit `da077ff4`. Its README recorded the four things that will silently produce wrong images if
skipped (capture at ≥1400px or a 70/30 section renders stacked; cache-bust the URL; read
`data-global-theme` back after each capture; take "before" from the branch base rather than a
stash). Audit evidence now belongs on the ticket or PR.

The one-off fixture builders that produced it were deleted after the audit. They were named for
their tickets, wired into no script, and are recoverable from the same git history.

Both carry a committed baseline of the failures that already existed when they landed, each with a reason and an owning ticket. The baselines may only ever shrink — adding to one to turn a red build green is not a fix. See "The contrast gate" in the `component-library-twig` README for how to retire a baseline entry.

---

### Other color use information

#### Components:

- **Banners**:`component-library-twig/components/02-molecules/banner/action/_yds-action-banner.scss` and `components/02-molecules/banner/grand-hero/_yds-grand-hero.scss` highlight great examples of re-mapping our `--color-link-base` and `--color-link-hover` variables to out theme color slots.
  - uses color slots `one`, `four`, and `five`.
- **Callouts**:`component-library-twig/components/02-molecules/callout/_yds-callout.scss`.
  - Uses color slots `one`, `four`, and `five`.
- **CTA**: `component-library-twig/components/01-atoms/controls/cta/_yds-cta.scss` uses its own themes `data-cta-theme` themes. For instances in which a CTA is pulled in to other components, the existing component-specific CSS variables are used. This way we can re-map these variables within the component which uses it.
  - Uses color slots `one`, `two` , `three`, `four`, `five`, `six`, `seven`.
- **Quote**: `component-library-twig/components/02-molecules/pull-quote/_yds-pull-quote.scss` uses global themes for `--color-pull-quote-accent` only.
  - Uses color slots `one`, `three`, and `five`.
- **Site Header**: `component-library-twig/components/03-organisms/site-header/_yds-site-header.scss`
  - Uses color slots `one`, `two`, and `three`.
  - Header Accents use slots `one`, `two` , `three`, `four`, `five`, `six`, `seven`.
- **Site Footer**: `component-library-twig/components/03-organisms/site-footer/_yds-site-footer.scss`
  - Uses color slots `one`, `three`, and `five`.
  - Footer Accents use slots `one`, `two` , `three`, `four`, `five`, `six`, `seven`.
- **Tabs**:
  - Uses color slots `one`, `two`, and `five`.
