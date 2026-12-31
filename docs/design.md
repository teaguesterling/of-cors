# Design

## Goal

A user writes a static app and hosts it nowhere. The app needs an https origin
and CORS headers on the page it is served as. The user has no server process to
run. This site "re-serves" the page with the headers the user chooses.

The site does not fix CORS for calls the app makes. Those depend on the other
server.

## Non-goals

- No change to what other servers reply.
- No reach to a device on the user's network. The user's browser does that, or fails.
- No server-side fetch of a user's target. The server never requests a URL a user names.
- Not an open proxy. Not a free host for look-alike pages.

## Three hosts

| Host | Holds | Rule |
|---|---|---|
| app (`of-cors.koowee.org`) | form, `/configure`, sign-in, viewer | https only; no other site's page runs here |
| echo (`of-cors-echo.koowee.org`) | `POST /serve` | sets and reads no cookie |
| cache (`of-cors-cache.koowee.org`) | cached pages at `/p/<26 characters>` | sets and reads no cookie; off until the browser matrix passes |

Every response on the echo and cache hosts carries:

    Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups
    X-Content-Type-Options: nosniff
    Referrer-Policy: no-referrer

The sandbox gives the served page an opaque origin. It cannot read cookies or
storage of any koowee.org host.

## Flow

1. The user enters a URL on the root page. A query or shorthand link only fills
   the form. It never ticks the cache box and never fetches.
2. `/configure` shows the CORS settings. The user names the scheme of each origin.
3. The user's browser downloads the page.
4. The browser posts the page and the settings to `/serve` with a signed token.
   The server checks the token and the `Origin` header, then returns the body
   with the headers.
5. Optional: a signed-in user stores the body in the cache. A stable URL on the
   cache host serves it. Opened as a top-level page, that URL redirects to a
   viewer on the app host. The viewer shows a fixed banner outside the frame.
6. Settings for each site sync in a sealed collection. The server holds only
   ciphertext.

## Header rules

Only these names are accepted: `Access-Control-Allow-Origin`, `-Allow-Methods`,
`-Allow-Headers`, `-Max-Age`, `-Allow-Credentials`, `-Expose-Headers`. Values
hold no line break and at most 256 characters. Origins are `scheme://host[:port]`.
The request `Origin` is never reflected. `*` with credentials is refused.
`null` is refused. A served page always has status 200. A refused request gets 400 (bad fields), 403 (no valid token or wrong `Origin`) or 405 (not POST), with a short plain-text body and the same safe headers.

## Token

An HMAC-signed token is valid from the second it is issued up to 60 seconds later (inclusive), works once, and is bound to the echo
host. The server keeps each nonce for 60 seconds so a second use fails. This is
the only server-side state in the echo path.

## Cache limits

- Body at most 1 MB.
- Pages expire after 7 days. The owner can delete earlier.
- Rate limit per account and per IP.
- `X-Robots-Tag: noindex`. A report address. Takedown by name in one step.
- An abuse log kept 30 days: page id, account, time, size. Never a body.
- Only these types are stored. HTML class: `text/html`, `application/xhtml+xml`,
  `image/svg+xml`, `text/xml`, `application/xml`. Data class: `application/json`,
  `text/plain`, `text/javascript`, `text/css`, `image/png`, `image/jpeg`,
  `image/gif`, `image/webp`.
- Only `/p/` followed by 26 lower-case letters or digits that exist in the store
  answers. Everything else is a fixed 404 that carries the headers above.

The cache switch is `CACHE_ENABLED`. Its default is `false`.

## Files on the server

Each host's document root is one folder under `public/`. Code in `src/` and the untracked `config.local.php` sit outside every document root, so no URL reaches them. Secrets live only in `config.local.php`. A test checks that this file is not under `public/`. `TOKEN_SECRET` must be at least 32 bytes; a shorter or empty one is an error, never a weak token.

## Host settings to check before go-live

These are PHP and web-server settings, not code. Check each on the live hosts and record the result.

- `display_errors` is off and `expose_php` is off, so a warning never prints into a response and no `X-Powered-By` header names the PHP version.
- Every response on the echo and cache hosts carries the three safe headers, including a 404, a 405 and a forced 500. Check with `curl -I`.
- No parent-domain cookie is set by any host, and the hosts send no `includeSubDomains` HSTS header.
- In the hosting panel, each host's document root is its own folder: `public/app`, `public/echo`, `public/cache`. Nothing else is a document root. `config.local.php`, `src/` and `web/` are outside every document root (the app host serves `web/` files itself, from a fixed list).
- The utote namespace for the cache has `allow_plain` on, with the `pages` and `page_parts` collections declared `sealed: false`. The settings collection stays sealed.

## Notes for the browser matrix

- The page that posts to the echo host (`/configure`) sends `Referrer-Policy: strict-origin-when-cross-origin`. With `no-referrer` or `same-origin` a browser sends `Origin: null` on that cross-origin form POST, and the echo host refuses it. Check in each engine that the echo host receives `Origin: https://of-cors.koowee.org`.

The home form posts the address to `/configure`, so a web server log never keeps it. A link with `?url=` still fills the form, and that address does appear in a log. Share such a link only for a page address that is not private.

