# of-cors

A small hosted site that serves a static app with the CORS headers you choose.

You have a page on a device or a server that you do not control. The page needs
an https origin and certain `Access-Control-*` headers. You enter its URL, pick
the headers, and the site serves a copy of the page with those headers. Your
browser downloads the page. The server never fetches a URL you name.

This site does **not** change what other servers reply. Headers on a page do not
affect the calls that page makes. See [docs/design.md](docs/design.md).

## Hosts

| Host | Job |
|---|---|
| `of-cors.koowee.org` | form, `/configure`, sign-in, viewer |
| `of-cors-echo.koowee.org` | `POST /serve`: echoes your page with your headers |
| `of-cors-cache.koowee.org` | optional page cache at `/p/<id>`; off by default |

## Develop

PHP 8.5 and PHPUnit.

    composer install
    vendor/bin/phpunit

A test scans every file in the repo for internal names and addresses. It must
pass on every commit.

## Deploy

`./deploy.sh` is a dry run. `./deploy.sh --go` sends `public/`, `src/` and
`web/` only. It never deletes remote files and never sends `config.local.php`.
Set `DEPLOY_TARGET` to an rsync destination first.

## Config

Each host's document root is its own folder under `public/` (`public/app`, `public/echo`, `public/cache`) and nothing else. `src/`, `web/` and `config.local.php` stay outside every document root. A test checks that the config file is not under `public/`.

Copy nothing by default. To change a setting, create `config.local.php` (not
tracked) that returns an array, for example `['TOKEN_SECRET' => '...']`.
`CACHE_ENABLED` stays `false` unless the file sets it to `true`.
