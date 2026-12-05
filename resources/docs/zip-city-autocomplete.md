# Swiss zip/city autocomplete API

Public JSON endpoint, served on the same domain as the website (no auth, no nonce, no CORS needed).
Provided by `LBWP\Theme\Component\ZipCityAutocomplete`, the theme must register that component
(bfb-s03 does).

## Request

```
GET /wp-json/lbwp/zip-city/search?q=<query>&limit=<n>
```

| Param   | Required | Description                                                         |
|---------|----------|---------------------------------------------------------------------|
| `q`     | yes      | Zip prefix (`25`, `2502`), city (`biel`, `bienne`, `zurich`, `zürich`, `zuerich`) or both (`2502 bi`) |
| `limit` | no       | Number of results, default 10, max 50                               |

- Fewer than 2 characters returns `[]`. Start requesting at 2 characters.
- City matching is case and accent insensitive and matches the start of any word (`bienne` finds `Biel/Bienne`).
- A zip-only query is sorted by zip. A city query puts cities starting with the query first, then sorts alphabetically.

## Response

`200`, always an array (empty if nothing matches). Every entry has zip **and** city:

```json
[
  {"zip": "2502", "city": "Biel/Bienne", "canton": "BE"},
  {"zip": "2503", "city": "Biel/Bienne", "canton": "BE"}
]
```

The same zip can appear more than once with different cities (e.g. `5415` → Nussbaumen AG, Rieden AG, Hertenstein AG).
The same city appears once per zip (Bern has many zips).

`429` when rate limited (120 uncached requests per IP and minute), with `Retry-After: 60`:

```json
{"code": "rate_limited", "message": "Zu viele Anfragen."}
```

Treat it like "no suggestions": don't retry in a loop, and never block the form because of it.
The user can always type zip and city manually.

## Implementation notes for the frontend

- Use one input (or both zip and city inputs) to call the same endpoint. On selection, fill **both** fields from the entry.
- Debounce input by ~250 ms and cancel stale requests (`AbortController`). Only render the response of the latest query.
- Keep a small in-memory `Map` cache per query string. Responses are also browser- and server-cached, so repeated queries are cheap.
- Build the URL with `URLSearchParams` (encoding of umlauts and spaces).
- Accessibility: use the ARIA combobox pattern (`role="combobox"`, `aria-expanded`, `aria-controls`, `aria-activedescendant`),
  arrow keys / Enter / Escape, and keep native `autocomplete="postal-code"` / `"address-level2"` on the inputs.

```js
const cache = new Map();
let controller = null;

/**
 * Returns zip/city suggestions for a query, [] on errors or rate limiting.
 * @param {string} query zip, city or "zip city"
 * @param {number} limit max results
 * @returns {Promise<Array<{zip: string, city: string, canton: string}>>}
 */
async function searchZipCity(query, limit = 10) {
  const q = query.trim();
  if (q.length < 2) return [];
  const key = `${q.toLowerCase()}|${limit}`;
  if (cache.has(key)) return cache.get(key);

  controller?.abort();
  controller = new AbortController();
  try {
    const params = new URLSearchParams({ q, limit: String(limit) });
    const response = await fetch(`/wp-json/lbwp/zip-city/search?${params}`, { signal: controller.signal });
    if (!response.ok) return [];
    const results = await response.json();
    cache.set(key, results);
    return results;
  } catch (e) {
    return [];
  }
}
```

The `catch` also swallows the `AbortError` of a superseded request, so check that the input still holds
the same query before rendering the results.
