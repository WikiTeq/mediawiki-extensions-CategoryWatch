# CategoryWatch

Main development Git repository on Gerrit: https://gerrit.wikimedia.org/r/#/admin/projects/mediawiki/extensions/CategoryWatch

Here is the Phabricator Diffusion: https://phabricator.wikimedia.org/diffusion/ECWA/

Mirror on GitHub: https://github.com/seanchen/CategoryWatch

MediaWiki extension CategoryWatch, https://www.mediawiki.org/wiki/Extension:CategoryWatch

Initial commit is forked from commit 4ad0f63:
https://github.com/OrganicDesign/extensions/tree/4ad0f631438ed16c05edfa08e65e0de00b4b1342/MediaWiki-Legacy/CategoryWatch

## What it does

When a page joins or leaves a category, people watching that category get an Echo notification (`categorywatch-add` / `categorywatch-remove`). Echo is optional. Without it, those people get an email when the wiki sends watchlist email and the address is confirmed. The editor does not get that email.

Putting those pages on the watchlist needs the `categorywatch-watch-pages` right. Only the sysop group has it until a wiki grants it more widely. Each such user then opts in with `categorywatch-page-watch` (Watchlist preferences). That watch covers the subject/talk pair. CategoryWatch removes it only when it created the row and no other watched category still lists the page. Turning the preference on catches up categories the user already watches. Turning it off drops those watches.

`php maintenance/run.php CategoryWatch:CleanupWatchPages` lists users who no longer have that right but still have the preference or copied pages. `--all --execute` turns the preference off and drops those pages. `--user=NAME --execute` does that for one user. `--include-with-right` is required before the script will clear someone who still has the right.
