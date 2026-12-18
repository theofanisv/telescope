<p align="center"><img width="391" height="83" src="/art/logo.svg" alt="Logo Laravel Telescope"></p>

<p align="center">
<a href="https://github.com/laravel/telescope/actions"><img src="https://github.com/laravel/telescope/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/telescope"><img src="https://img.shields.io/packagist/dt/laravel/telescope" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/telescope"><img src="https://img.shields.io/packagist/v/laravel/telescope" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/telescope"><img src="https://img.shields.io/packagist/l/laravel/telescope" alt="License"></a>
</p>

## About this fork

This is [theofanisv/telescope](https://github.com/theofanisv/telescope): Laravel Telescope with additions for debugging in production. It keeps the package name `laravel/telescope` and its namespace, so it replaces the official package without any other change in a project. The work is on the `enhanced` branch.

### What it adds

**Search by several tags at once, or without a tag**, in the dashboard's search box and in `telescope:list --tag=`:

| Search | Finds the entries tagged |
| --- | --- |
| `a & b` (or `a && b`) | `a` and `b` |
| `a, b` | `a` or `b` |
| `a & b, c` | `a`, and `b` or `c` |
| `a & !b` | `a` and not `b` |
| `!a & !b` | neither `a` nor `b` |

A `!` belongs to the one tag after it, so `!a, b` finds the entries without `a` or with `b`. A tag that itself contains `&` or `,`, or starts with `!`, cannot be searched for.

A search starts from the tags it has to find. When every part between `&` has a `!` in it (`!a`, `a, !b`, `!a & !b`), there is none, and it reads the entries from the newest backwards until it has a page: all of them when little matches. One tag to find beside the `!`, as in `a & !b`, keeps it fast.

In a shell, put the value in single quotes (`--tag='slow & !Auth:42'`): an interactive bash or zsh expands a `!` inside double quotes.

**Search by a part of a tag, or by a URL**, in the same box and option:

| Search | Finds the entries |
| --- | --- |
| `Auth:4*` | with a tag that starts with `Auth:4` |
| `*:42` | with a tag that ends with `:42` |
| `/api/users/5` | of the requests to that path |
| `/api/users/*` | of the requests whose path starts with `/api/users/` |
| `users/5` | of the requests with `users/5` in their path, such as `/api/users/52/edit` |
| `users/*/edit` | of the requests with `users/` and later `/edit` in their path |
| `users/5 & !*/edit` | of the requests with `users/5` in their path, unless it ends with `/edit` |

A `*` stands for any text, in any term. Every request is tagged with its path, without the query string, and a term with a `/` is read as a path: the whole path when it starts with the `/`, the pattern as written when it starts with a `*`, and otherwise a part of a path, wherever it is. Such a part also finds any other tag that starts with it.

Only requests have that tag, and those recorded by an earlier version have none. It is the path as the client sent it, so a percent-encoded path is found by its encoded text, and it is cut at 255 characters. A tag that contains a `*` cannot be searched for as it is, like one with a `&` or a `,`: a part of it beside that character finds it. The characters `%`, `_` and `\` stand for themselves.

A whole path is found as any tag is. On MySQL, a pattern whose text comes first (`Auth:4*`, `/api/users/*`) reads only the tags that start with it. A part of a path reads the path of every recorded request, and a pattern that starts with `*` every tag. On a table of 2 million entries, half of them requests, that took a quarter of a second for a part of a path and nearly a second for a leading `*`, on every load and on each poll of an open tab. A pattern that more than a thousand tags match is searched as a frequent tag is, which took up to 3 s there.

**Search by time**, in the dashboard's time field beside the search box and in `telescope:list --time=`:

| Time | Finds the entries recorded |
| --- | --- |
| `2026-03-01` | on that day |
| `2026-03-01 13` | in that hour |
| `2026-03-01 13:32` | in that minute |
| `2026-03-01 13:32:05` | in that second |
| `2026-03-01 13:00 - 2026-03-01 15:00` | from 13:00 to the end of 15:00 |
| `13:32` or `13:00 - 15:00` | today, in that minute or period |

A period includes its last day, hour, minute or second, and its end takes the date of its start when it has none: `2026-03-01 13:00 - 15:00`. Times are read by the application's clock (`app.timezone`), the one the entries were recorded by, and the field's tooltip names it. The tags and the time narrow the same list, which then shows each entry's clock time instead of its age. A search by time lists every occurrence of an exception, each on its own row, where the list otherwise shows one row for all of them.

A text that is not a time is refused with the reason: the dashboard shows it where the entries would be and the command prints it.

A search by time first reads the time index for its period, to learn which entries the period spans, and lists only among those. Its cost therefore grows with the entries of the period, not with the table: a minute, an hour or a day is immediate, and a whole month of a busy application is where it starts to show.

### Installing it

Add the repository to the project's `composer.json`, then update the package:

```json
"repositories": [
    {"type": "vcs", "url": "https://github.com/theofanisv/telescope"}
]
```

```bash
composer update laravel/telescope
```

Composer then takes `laravel/telescope` from this repository instead of Packagist. The compiled dashboard is part of the package, so there is nothing to publish.

### Versions

A release is tagged as the upstream release it is built on, plus one more number: `v5.29.0.1` is the first release on top of upstream's `v5.29.0` and `v5.29.0.2` the second. Only these tags are pushed here. Upstream's own tags are never pushed, because a newer one would outrank them and Composer would install the official code.

### Taking a new upstream release

```bash
git fetch upstream --tags              # upstream is https://github.com/laravel/telescope.git
git switch enhanced
git merge v5.30.0                      # the new upstream release; it stops on dist/app.js
composer update && npm ci              # this repository has no composer.lock
npm run build                          # writes dist/ again from the merged sources
vendor/bin/phpunit; npm test
git add dist && git commit --no-edit   # concludes the merge
git tag v5.30.0.1
git push origin enhanced v5.30.0.1     # never `git push --tags`
```

The merge stops on `dist/app.js` because both sides rebuild that file, and the build resolves it. When a merge goes through by itself, commit the rebuilt `dist/`, if it changed, as "Compile assets" instead. `QueryWatcherTest::test_query_watcher_can_tag_slow_queries` is upstream's and expects a 300-row insert to take more than 0.2 ms, so it can fail on a fast machine; every other test must pass.

## Introduction

Laravel Telescope is an elegant debug assistant for the Laravel framework. Telescope provides insight into the requests coming into your application, exceptions, log entries, database queries, queued jobs, mail, notifications, cache operations, scheduled tasks, variable dumps and more. Telescope makes a wonderful companion to your local Laravel development environment.

<p align="center">
<img src="https://laravel.com/img/docs/telescope-example.png">
</p>

## Official Documentation

Documentation for Telescope can be found on the [Laravel website](https://laravel.com/docs/telescope).

## Contributing

Thank you for considering contributing to Telescope! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/telescope/security/policy) on how to report security vulnerabilities.

## License

Laravel Telescope is open-sourced software licensed under the [MIT license](LICENSE.md).
