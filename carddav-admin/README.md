# carddav-admin

Single-file PHP web interface for administering contacts on a CardDAV
server (Baikal, Radicale, or any RFC 6352 server).

The CardDAV server is the only data store. This file keeps no state
of its own and needs no database or build step.

## Features

- Address book discovery (principal, addressbook-home-set, collections)
- List contacts, search, filter by group (vCard `CATEGORIES`)
- Create, edit, and delete contacts: name, organisation, title,
  groups, phone numbers, email addresses
- vCard fields outside the form (photo, UID, custom fields) are
  preserved unchanged on save
- Writes are guarded by etags (`If-Match` / `If-None-Match`), so a
  card changed on another device produces a conflict message instead
  of being overwritten
- Export an address book as a `.vcf` file
- Sticky menu strip and status bar; create and edit forms open in
  popovers over the list, preserving scroll position
- Light and dark colour schemes, responsive layout
- Plain PHP; requires the curl and DOM extensions
- The browser needs popover support and JavaScript for the edit form

## Install

1. Copy `carddav_admin.php` to a PHP host.
2. Set `DAV_BASE` at the top of the file to the CardDAV endpoint,
   for example `https://example.com/dav.php` for Baikal.
   The `CARDDAV_BASE` environment variable overrides it.
3. Serve the file over HTTPS. The login form carries the CardDAV
   password.
4. Open the page and sign in with the CardDAV account.

## Security

- Credentials are held in the PHP session and are not written to disk.
- The session cookie is HttpOnly and SameSite=Lax, and Secure when
  served over HTTPS.
- Write actions require a CSRF token.
- Requests go only to the configured `DAV_BASE` host.

## Limits

- The additional-name, prefix, and suffix parts of the vCard `N`
  field are reset when a card is saved.
- Photos are preserved but cannot be edited.

## Tests

`tests/mock_dav.py` is a minimal mock CardDAV server (Python 3,
standard library only) for exercising the interface locally:

    python3 tests/mock_dav.py
    CARDDAV_BASE=http://127.0.0.1:8765/dav/ php -S 127.0.0.1:8766

Sign in as `demo` / `secret`.

## License

MIT.
