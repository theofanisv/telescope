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

**Search by a part of a tag**, in the same box and option:

| Search | Finds the entries |
| --- | --- |
| `Auth:4*` | with a tag that starts with `Auth:4` |
| `*:42` | with a tag that ends with `:42` |
| `*Order*` | with a tag that has `Order` in it |

A `*` stands for any text, in any term. A tag that contains a `*` cannot be searched for as it is, like one with a `&` or a `,`: a part of it beside that character finds it. The characters `%`, `_` and `\` stand for themselves.

On MySQL, a pattern whose text comes first (`Auth:4*`) reads only the tags that start with it, and one that starts with `*` reads every tag: nearly a second on a table of 2 million entries. A pattern that more than a thousand tags match is searched as a frequent tag is, which took up to 3 s there. These are the times of a search that goes through all the entries, which the newest ones often spare it: see below.

Requests are not tagged with their path. `v5.29.0.3` tagged each request with it, and the tags it stored are found as any tag is, whole or with a `*`: `*users/5*` finds them, `users/5` no longer does.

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

**The time stays while you move between the lists.** A list opened from the sidebar takes the time of the list you came from, so the requests of a minute become its queries, its jobs or its log lines in one click. The tags are not carried. A link with a search of its own, such as a tag on an entry's page, is taken as it is and the time ends there, and the sidebar link of the list you are on clears its search. A step back or forward shows each page as it was. On an entry's page the time is a link to the entries of that type recorded in the same minute. The batches have no search box and take no part in this.

**A search looks among the newest entries first.** A tag is first looked for among the newest thousand entries of its type, each of them asked for its own tags. When those hold a page of matches, they are the answer, in 3 to 6 ms on a table of 2 million entries. What that saves depends on how the database would have run the search, which is its own estimate. Where MySQL 8 read the entries from the newest down and stopped at a page, as it did there for a tag on two thirds of the requests, the list took 2 ms already and is now 1 to 3 ms slower. Where it read every row of the tag and sorted them, as it did for a tag on a third of the requests, the list took 1.9 s and now takes 5 ms. When they hold fewer, the search goes on among all the entries as described above, 4 to 11 ms later than it used to. So a tag that many entries have but none of the recent ones, a pattern that little matches and a search that finds nothing cost what they did. "Load older" looks among the thousand entries before the last one shown in the same way. A search by time has its own bounds and skips this step. So do a search among the exceptions, which also lists the earlier occurrences that the list hides, and a search of every type at once, which `telescope:list --tag=` without a type is.

**An open list asks only for what is new.** Every 2.5 seconds a list asks whether something was recorded since, and it asks only for the entries after the newest one it shows, where it repeated the whole search and took as long as it did: 1 to 5 ms on that table, where the checks of the slow searches took 0.3 to 2.5 s and those of the fast ones under 1 ms. The cost grows with what was recorded since that entry without a match: 0.1 s there once a hundred thousand entries were. A list that shows no entry has none to ask after, and repeats its search each time.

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

A release is tagged as the upstream release it is built on, plus one more number: `v5.29.0.1` is the first release on top of upstream's `v5.29.0` and `v5.29.0.2` the second. Only these tags are pushed here. Upstream's own tags are never pushed, because a newer one would outrank them and Composer would install the official code. A tag is made on `enhanced` after a pull request is merged, for this fork's own changes as for an upstream release, and a pushed tag is never moved.

### Taking a new upstream release

A release comes in on a branch of its own and reaches `enhanced` through a pull request, as every change does: the tests run on pull requests, not on pushes to `enhanced`.

```bash
git fetch upstream --tags              # upstream is https://github.com/laravel/telescope.git
git switch -c upstream-v5.30.0 enhanced
git merge v5.30.0                      # the new upstream release; it stops on dist/app.js
composer update && npm ci              # this repository has no composer.lock
npm run build                          # writes dist/ again from the merged sources
vendor/bin/phpunit; npm test
git add dist && git commit --no-edit   # concludes the merge
git push origin upstream-v5.30.0
gh pr create -R theofanisv/telescope --base enhanced --head upstream-v5.30.0
```

When its checks pass, merge it with a merge commit. Squash and rebase are switched off here: either would give upstream's commits new ids, and the next upstream merge would conflict on all of them. Once the "compile assets" run of the merge has finished, tag it:

```bash
git switch enhanced && git pull
git tag v5.30.0.1
git push origin v5.30.0.1              # never `git push --tags`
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
