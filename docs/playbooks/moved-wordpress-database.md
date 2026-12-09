# Playbook: a WordPress site moved into another cPanel account says "Error establishing a database connection"

Proven by hand on a customer site on 2026-12-09; the names below are examples.

## The case

A site `shop.example` moved from its own account `shopex` into account `newacct` on another server, as an addon
domain. DNS already points to the new server. The old hosting service may still be Active in WHMCS.

The site answers 500 with "Error establishing a database connection".

## What to read (all reads, as the account's own cPanel user)

| Read | Example result |
|---|---|
| DomainInfo `single_domain_data` | addon domain, folder `/home/newacct/shop.example` |
| `wp-config.php` (names only, never the password) | DB_NAME `shopex_wp189`, DB_USER `shopex_wp189`, DB_HOST `localhost` |
| Mysql `list_databases` | `newacct_wp189` (user `newacct_wp189`), other databases with their own users |

**Cause, part 1:** cPanel puts the account name and `_` in front of every database and database user. After the
move, the database `shopex_wp189` lives on as `newacct_wp189`, its user as `newacct_wp189`, but `wp-config.php`
still names the old ones.

**Cause, part 2 (common):** with the names corrected the site still cannot connect. The database user was created
again in the new account with another password than the one in `wp-config.php`.

## What to change

1. Keep a copy of `wp-config.php` outside the web folder (it holds the database password).
2. In `wp-config.php`, change DB_NAME and DB_USER to the prefixed names. Each must occur exactly once; nothing else
   changes. Check the site.
3. Still "Error establishing a database connection": check that no other site of the account uses that database
   user (it has rights on this one database only), then set the user's password to the one `wp-config.php` holds
   (cPanel, MySQL Databases, or `Mysql::set_password`). The password is never shown or saved anywhere else.
4. Check the site and its login page. Delete the saved copy once the site is confirmed fine.

Step 2 can be undone by copying the saved file back. Step 3 cannot: cPanel cannot read a password back.
Leave the old account alone until the customer confirms the moved site is complete.

## How Sahdev does this by itself (6.9.48)

In the fix chat (admin Site fixes, the staff app, and the customer's live chat with their PIN):

1. Every look reads `wp-config.php`'s names when the site answers with a server or database error, and lists the
   account's databases with the users that have rights on each (`AccountOps::wpDb`).
2. When the database it names is missing and exactly one database has the same name after the account prefix, Sahdev
   offers **"Point WordPress to database <copy> (user <copy user>)"** (`wp_db`): only the two names change, through
   the change engine (site checked before and after, undone by itself when the site gets worse, undo for 48 hours).
3. After any fix is applied, the chat checks the site again. While it still shows "Error establishing a database
   connection" with the right names, Sahdev offers **"Set the password of database user <user> to the one WordPress
   uses"** (`db_password`). It is offered only when that user has rights on this one database, so nothing else in the
   account logs in with it. One-way: the card says there is no undo.
4. With Sahdev Cloud connected, the AI drives these steps from the chat: it reads the databases, error logs and files it
   needs, explains the cause, and calls up the fix cards. A person presses Apply.

What it does not do: restore a database that was not moved at all, or fix a database on another server (DB_HOST not
localhost). The chat says so and gives the steps for a person.
