# Search results page: banners, filters and the no-results message

The connector adds three blocks to the search results page. Their content comes
from the gateway, so a merchant changes it in Seekmodo and not in store files.

Nothing is added in off or shadow mode, when the gateway did not supply the
results, or when an older gateway sends no display data.

## Position

The connector buffers the results page and inserts the blocks on the server
before the page is sent. It starts in
`NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS`, which runs before any theme file,
so it needs no JavaScript and nothing moves while the page loads.

To choose the position, put an empty element anywhere in the page body:

```html
<div id="seekmodo-banners"></div>
<div id="seekmodo-no-results"></div>
<div id="seekmodo-filters"></div>
```

Without them, the blocks go in the first of these places that exists:

1. above the element with id `productListing`
2. below the heading in `searchResultsDefault`, `advSearchResultsDefault` or
   `.centerColumn`
3. below the heading in `<main>`
4. at the end of the page

All banners go in `seekmodo-banners`, including those with a sidebar or inline
position, because themes have no common place for those. The class
`seekmodo-banner--sidebar` or `seekmodo-banner--inline` keeps the choice for
styling.

Themes that load the product list with JavaScript replace only their own list;
the blocks do not update until the next full page load.

## When nothing is found

| Search | Page |
|---|---|
| Filters selected, no match | No products, a short text and a link that clears the filters |
| No match anywhere | The merchant's message, and any banners |
| No match anywhere, and no message or banner set | Zen Cart redirects to the search form, as before |
| Gateway finds nothing, Enhanced Native or Zen Cart does | Their products, without the message |

The theme's own "no products" text still shows below the message.

## Styling

The styles are inserted before the theme's stylesheets, so a theme rule with
the same selector wins. Fonts and colours come from the theme.

| CSS variable | Default | Sets |
|---|---|---|
| `--seekmodo-accent` | text colour | selected box and chip border |
| `--seekmodo-background` | `#fff` | ring inside a selected box |
| `--seekmodo-border` | translucent grey | group border |
| `--seekmodo-radius` | `4px` | corners |
| `--seekmodo-gap` | `1rem` | space below each block |
| `--seekmodo-list-height` | `16rem` | height before a group scrolls |

```css
:root { --seekmodo-accent: #0a5; --seekmodo-radius: 0; }
.seekmodo-filters .seekmodo-filters__chip { background: #eee; }
```

| Class | Element |
|---|---|
| `seekmodo-banner`, `seekmodo-banner--top`, `--sidebar`, `--inline` | one banner |
| `seekmodo-no-results` | the merchant's message |
| `seekmodo-filters` | the filter block |
| `seekmodo-filters__empty` | text when the filters match nothing |
| `seekmodo-filters__active`, `__chips`, `__chip`, `__clear` | selected filters and the clear link |
| `seekmodo-filters__groups`, `__group`, `__label`, `__list` | groups; `__group` also has `data-field` |
| `seekmodo-filters__option`, `.is-selected`, `__value`, `__count` | one value |

The link styles for `__option` and `__chip` need `.seekmodo-filters` in front,
as in the example.

The texts are the `TEXT_SEEKMODO_FILTERS_*` constants in the plugin's language
files. A yes/no field such as `in_stock` shows `..._YES` and `..._NO`.
