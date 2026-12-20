<?php
/*
 * carddav_admin.php — single-file CardDAV contact administration.
 *
 * Drop beside your Baikal (or any CardDAV server), open in a browser,
 * sign in with the CardDAV account. The CardDAV server is the only
 * data store; this file keeps no state of its own. Credentials live
 * in the PHP session only.
 *
 * Configure DAV_BASE below (your CardDAV endpoint, e.g. Baikal's
 * https://example.com/dav.php), or set environment CARDDAV_BASE.
 * Serve over HTTPS only — the login form carries your DAV password.
 */

define('DAV_BASE', getenv('CARDDAV_BASE') ?: 'https://dav.example.com/dav.php');

session_set_cookie_params(array('httponly' => true, 'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')));
session_start();

/*
 * class dav — the CardDAV client. Static methods only, no state:
 * credentials are read from the session on every request, so there is
 * nothing to construct and nothing to keep in sync.
 *
 * Decision tree for every operation in this file:
 *   not signed in            -> login form, nothing else runs
 *   signed in, no action     -> list contacts of the chosen book
 *   signed in + POST action  -> CSRF check first, then the write,
 *                               then fall through to the list with a
 *                               status message (no redirect, so the
 *                               message survives)
 */
class dav {
    /*
     * One HTTP request to the DAV server.
     * Returns array(status_code, response_headers, body).
     * Status 0 means curl itself failed; body then holds the error text.
     * Callers branch on the status code: 207 = multistatus success for
     * PROPFIND/REPORT, 200/201/204 = write success, 401 = bad login,
     * 412 = etag conflict (card changed elsewhere).
     */
    public static function request($method, $url, $body = null, $headers = array()) {
        /* Credentials travel with every request, so a request must
           never leave the configured origin. Hrefs come from the
           server and from form fields; either could point elsewhere
           (absolute URL to another host). Refuse those here, in the
           one place every request passes through. */
        if (!self::same_origin($url)) {
            return array(0, array(), 'Refusing request to a different origin than DAV_BASE.');
        }
        $ch = curl_init($url);
        $h = array('Authorization: Basic ' . base64_encode($_SESSION['user'] . ':' . $_SESSION['pass']),
                   'Content-Type: application/xml; charset=utf-8');
        foreach ($headers as $x) $h[] = $x;
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_TIMEOUT => 30,
        ));
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        if ($raw === false) return array(0, array(), 'curl: ' . curl_error($ch));
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $resp_headers = array();
        foreach (explode("\r\n", substr($raw, 0, $hsize)) as $line) {
            if (strpos($line, ':') !== false) {
                list($k, $v) = explode(':', $line, 2);
                $resp_headers[strtolower(trim($k))] = trim($v);
            }
        }
        return array($code, $resp_headers, substr($raw, $hsize));
    }

    /* True when $url has the same scheme, host and port as DAV_BASE.
       Default ports are normalised, so https://host and
       https://host:443 count as the same origin. */
    public static function same_origin($url) {
        $a = parse_url(DAV_BASE); $b = parse_url($url);
        if (!$a || !$b || empty($b['scheme']) || empty($b['host'])) return false;
        $port = function ($u) {
            if (isset($u['port'])) return $u['port'];
            return strtolower($u['scheme']) === 'https' ? 443 : 80;
        };
        return strtolower($a['scheme']) === strtolower($b['scheme'])
            && strtolower($a['host']) === strtolower($b['host'])
            && $port($a) === $port($b);
    }

    /*
     * Resolve a possibly-relative href against the DAV_BASE origin.
     * Servers return hrefs in three shapes: absolute URL, absolute path
     * (/dav/...), or relative path. The first two are handled directly;
     * relative ones are appended to DAV_BASE. Getting this wrong is the
     * classic CardDAV client bug, hence one central place for it.
     */
    public static function abs($href) {
        if (preg_match('#^https?://#', $href)) return $href;
        $p = parse_url(DAV_BASE);
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if ($href !== '' && $href[0] === '/') return $origin . $href;
        return rtrim(DAV_BASE, '/') . '/' . $href;
    }

    /*
     * First <href> inside the named element of a multistatus response.
     * Namespace-agnostic on purpose: servers prefix DAV: elements as
     * d:, D:, or not at all, so we match by local name only.
     * Returns null when the element or its href is absent.
     */
    public static function prop_href($xml, $local) {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml)) return null;
        foreach ($doc->getElementsByTagNameNS('*', $local) as $el) {
            foreach ($el->getElementsByTagNameNS('*', 'href') as $h) return trim($h->textContent);
        }
        return null;
    }

    /*
     * Discovery, the standard CardDAV chain (RFC 6352 §6):
     *   PROPFIND DAV_BASE            -> current-user-principal
     *   PROPFIND principal           -> addressbook-home-set
     *   PROPFIND home, Depth: 1     -> collections; keep those whose
     *                                   resourcetype contains <addressbook>
     * Each step can fail independently; any non-207 aborts with that
     * status so the login form can report it. Returns
     * array(status, books) where books is a list of href+name pairs.
     * Runs once at login; the book list is cached in the session.
     */
    public static function addressbooks() {
        $body = '<?xml version="1.0"?><propfind xmlns="DAV:"><prop><current-user-principal/></prop></propfind>';
        list($code, , $xml) = self::request('PROPFIND', DAV_BASE, $body, array('Depth: 0'));
        if ($code !== 207) return array($code, array());
        $principal = self::prop_href($xml, 'current-user-principal');
        if (!$principal) return array(0, array());

        $body = '<?xml version="1.0"?><propfind xmlns="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav">'
              . '<prop><C:addressbook-home-set/></prop></propfind>';
        list($code, , $xml) = self::request('PROPFIND', self::abs($principal), $body, array('Depth: 0'));
        if ($code !== 207) return array($code, array());
        $home = self::prop_href($xml, 'addressbook-home-set');
        if (!$home) return array(0, array());

        $body = '<?xml version="1.0"?><propfind xmlns="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav"><prop>'
              . '<displayname/><resourcetype/></prop></propfind>';
        list($code, , $xml) = self::request('PROPFIND', self::abs($home), $body, array('Depth: 1'));
        if ($code !== 207) return array($code, array());
        $books = array();
        $doc = new DOMDocument();
        if (@$doc->loadXML($xml)) {
            foreach ($doc->getElementsByTagNameNS('*', 'response') as $resp) {
                $is_book = $resp->getElementsByTagNameNS('*', 'addressbook')->length > 0;
                if (!$is_book) continue;
                $href = null; $name = null;
                foreach ($resp->getElementsByTagNameNS('*', 'href') as $h) { $href = trim($h->textContent); break; }
                foreach ($resp->getElementsByTagNameNS('*', 'displayname') as $d) { $name = trim($d->textContent); break; }
                if ($href) $books[] = array('href' => $href, 'name' => $name !== '' && $name !== null ? $name : basename(rtrim($href, '/')));
            }
        }
        return array(207, $books);
    }

    /*
     * All cards in one address book, in a single REPORT round-trip
     * (addressbook-query asking for getetag + address-data).
     * The etag is the card's version stamp: it is carried through the
     * edit form and sent back as If-Match on save/delete, which is
     * what makes concurrent edits detectable instead of destructive.
     * Returns array(status, cards); each card is href+etag+vcard text.
     */
    public static function cards($book_href) {
        $body = '<?xml version="1.0"?><C:addressbook-query xmlns="DAV:" xmlns:C="urn:ietf:params:xml:ns:carddav">'
              . '<prop><getetag/><C:address-data/></prop></C:addressbook-query>';
        list($code, , $xml) = self::request('REPORT', self::abs($book_href), $body, array('Depth: 1'));
        if ($code !== 207) return array($code, array());
        $cards = array();
        $doc = new DOMDocument();
        if (@$doc->loadXML($xml)) {
            foreach ($doc->getElementsByTagNameNS('*', 'response') as $resp) {
                $href = null; $etag = null; $data = null;
                foreach ($resp->getElementsByTagNameNS('*', 'href') as $h) { $href = trim($h->textContent); break; }
                foreach ($resp->getElementsByTagNameNS('*', 'getetag') as $e) { $etag = trim($e->textContent); break; }
                foreach ($resp->getElementsByTagNameNS('*', 'address-data') as $d) { $data = $d->textContent; break; }
                if ($href && $data !== null && trim($data) !== '') {
                    $cards[] = array('href' => $href, 'etag' => $etag, 'vcard' => $data);
                }
            }
        }
        return array(207, $cards);
    }
}

/*
 * class vcard — minimal vCard 3.0 handling. Deliberately not a full
 * parser: we only understand the fields the form edits, and treat
 * everything else as opaque lines to carry through unchanged.
 */
class vcard {
    /*
     * Split vCard text into logical lines, undoing folding
     * (a line starting with space/tab continues the previous line).
     */
    public static function lines($text) {
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $out = array();
        foreach (explode("\n", $text) as $l) {
            if ($l !== '' && ($l[0] === ' ' || $l[0] === "\t") && $out) $out[count($out) - 1] .= substr($l, 1);
            else if ($l !== '') $out[] = $l;
        }
        return $out;
    }
    /* All values of one field, unescaped. Parameters are ignored here;
       rebuild() is the place that preserves them. */
    public static function get($lines, $name) {
        $vals = array();
        foreach ($lines as $l) {
            if (preg_match('/^' . $name . '(;[^:]*)?:(.*)$/i', $l, $m)) $vals[] = self::unescape($m[2]);
        }
        return $vals;
    }
    public static function unescape($s) {
        return str_replace(array('\\n', '\\,', '\\;', '\\\\'), array("\n", ',', ';', '\\'), $s);
    }
    public static function escape($s) {
        /* Normalise CR/CRLF to LF first: a bare CR left in a value
           would act as a line break in the emitted card. */
        $s = str_replace(array("\r\n", "\r"), "\n", $s);
        return str_replace(array('\\', "\n", ',', ';'), array('\\\\', '\\n', '\\,', '\\;'), $s);
    }
    /*
     * Build the new vCard text from the current card plus form values.
     *
     * Decision tree per existing line:
     *   BEGIN / END / VERSION   -> dropped, re-emitted canonically
     *   editable field          -> dropped, re-emitted from the form
     *                              (TEL/EMAIL keep their original
     *                              parameters, e.g. TYPE=CELL, matched
     *                              by position)
     *   anything else           -> kept byte-identical (PHOTO, UID,
     *                              BDAY, X- fields, future fields)
     * Empty form fields are omitted rather than emitted empty, so
     * clearing a field in the form removes it from the card.
     * Output is folded at 75 octets with CRLF endings (RFC 6350 §3.2).
     */
    public static function rebuild($text, $f) {
        $lines = self::lines($text);
        $editable = array('FN', 'N', 'ORG', 'TITLE', 'CATEGORIES', 'TEL', 'EMAIL');
        $kept = array(); $old_tel = array(); $old_email = array();
        foreach ($lines as $l) {
            if (!preg_match('/^([A-Za-z0-9-]+)(;[^:]*)?:(.*)$/', $l, $m)) continue;
            $name = strtoupper($m[1]);
            if ($name === 'BEGIN' || $name === 'END' || $name === 'VERSION') continue;
            if ($name === 'TEL') $old_tel[] = $m[2];
            if ($name === 'EMAIL') $old_email[] = $m[2];
            if (!in_array($name, $editable)) $kept[] = $l;
        }
        $out = array('BEGIN:VCARD', 'VERSION:3.0');
        $out[] = 'N:' . self::escape($f['family']) . ';' . self::escape($f['given']) . ';;;';
        $out[] = 'FN:' . self::escape($f['fn']);
        if ($f['org'] !== '') $out[] = 'ORG:' . self::escape($f['org']);
        if ($f['title'] !== '') $out[] = 'TITLE:' . self::escape($f['title']);
        if ($f['group'] !== '') $out[] = 'CATEGORIES:' . implode(',', array_map(array('vcard', 'escape'), array_map('trim', explode(',', $f['group']))));
        foreach ($f['tels'] as $i => $t) {
            if ($t === '') continue;
            $out[] = 'TEL' . (isset($old_tel[$i]) ? $old_tel[$i] : ';TYPE=CELL') . ':' . self::escape($t);
        }
        foreach ($f['emails'] as $i => $e) {
            if ($e === '') continue;
            $out[] = 'EMAIL' . (isset($old_email[$i]) ? $old_email[$i] : '') . ':' . self::escape($e);
        }
        foreach ($kept as $l) $out[] = $l;
        $out[] = 'END:VCARD';
        /* Fold at 75 octets, backing off so a multi-byte UTF-8
           character is never split across the fold: continuation
           bytes match 10xxxxxx, so while the byte after the cut is
           one, move the cut left. */
        $folded = array();
        foreach ($out as $l) {
            while (strlen($l) > 75) {
                $cut = 75;
                while ($cut > 1 && (ord($l[$cut]) & 0xC0) === 0x80) $cut--;
                $folded[] = substr($l, 0, $cut); $l = ' ' . substr($l, $cut);
            }
            $folded[] = $l;
        }
        return implode("\r\n", $folded) . "\r\n";
    }
}

/* Escape for HTML output. Every value printed goes through this. */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/* Per-session CSRF token, created lazily, embedded in every form. */
function csrf() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function check_csrf() {
    return isset($_POST['csrf']) && hash_equals(csrf(), $_POST['csrf']);
}

/*
 * ---------------- actions ----------------
 * Routing is a flat if-chain on ?action=, in this order:
 *   login   POST, only when signed out in effect; verifies credentials
 *           by running discovery — success caches the book list in the
 *           session, failure clears the credentials again
 *   logout  destroys the session
 *   save    POST + CSRF; re-fetch card, rebuild, PUT with If-Match
 *   delete  POST + CSRF; DELETE with If-Match
 *   create  POST + CSRF; PUT new UID-named card with If-None-Match: *
 *   export  GET; streams the book as one .vcf download, then exits
 * Anything else falls through to the list page below.
 */
$action = isset($_GET['action']) ? $_GET['action'] : '';
$msg = '';

if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf()) { $msg = 'Bad CSRF token.'; }
    else {
    $_SESSION['user'] = trim(isset($_POST['user']) ? $_POST['user'] : '');
    $_SESSION['pass'] = isset($_POST['pass']) ? $_POST['pass'] : '';
    list($code, $books) = dav::addressbooks();
    if ($code === 207) {
        /* New session id after login, so an id fixed before login
           cannot be reused; fresh CSRF token with it. */
        session_regenerate_id(true);
        unset($_SESSION['csrf']);
        $_SESSION['books'] = $books;
        header('Location: ?'); exit;
    }
    $msg = 'Login failed (HTTP ' . $code . '). Check username, password, DAV_BASE.';
    unset($_SESSION['user'], $_SESSION['pass']);
    }
}
if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST' && check_csrf()) {
    session_destroy();
    header('Location: ?'); exit;
}

$logged_in = !empty($_SESSION['user']) && isset($_SESSION['books']);

if ($logged_in && $action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf()) { $msg = 'Bad CSRF token.'; }
    else {
        $href = $_POST['href']; $etag = $_POST['etag'];
        /* Re-fetch current card, rebuild from it, PUT with If-Match. */
        list($code, , $current) = dav::request('GET', dav::abs($href));
        if ($code !== 200) {
            $msg = 'Could not re-fetch card (HTTP ' . $code . ').';
        } else {
            $f = array(
                'fn' => trim($_POST['fn']), 'given' => trim($_POST['given']),
                'family' => trim($_POST['family']), 'org' => trim($_POST['org']),
                'title' => trim($_POST['title']), 'group' => trim($_POST['group']),
                'tels' => array_map('trim', explode("\n", $_POST['tels'])),
                'emails' => array_map('trim', explode("\n", $_POST['emails'])),
            );
            $body = vcard::rebuild($current, $f);
            $headers = array('Content-Type: text/vcard; charset=utf-8');
            if ($etag !== '') $headers[] = 'If-Match: ' . $etag;
            list($code, , $resp) = dav::request('PUT', dav::abs($href), $body, $headers);
            $msg = ($code === 200 || $code === 201 || $code === 204)
                ? 'Saved ' . $f['fn'] . '.'
                : 'Save failed (HTTP ' . $code . ')' . ($code === 412 ? ' — card changed elsewhere, reload.' : '.');
        }
    }
}
if ($logged_in && $action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf()) { $msg = 'Bad CSRF token.'; }
    else {
        $headers = array();
        if (!empty($_POST['etag'])) $headers[] = 'If-Match: ' . $_POST['etag'];
        list($code) = dav::request('DELETE', dav::abs($_POST['href']), null, $headers);
        $msg = ($code === 200 || $code === 204) ? 'Deleted.' : 'Delete failed (HTTP ' . $code . ').';
    }
}

if ($logged_in && $action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf()) { $msg = 'Bad CSRF token.'; }
    else if (!isset($_SESSION['books'][(int)(isset($_POST['book']) ? $_POST['book'] : -1)])) {
        $msg = 'Unknown address book.';
    }
    else {
        $book = $_SESSION['books'][(int)$_POST['book']]['href'];
        $uid = bin2hex(random_bytes(16));
        $f = array(
            'fn' => trim($_POST['fn']), 'given' => trim($_POST['given']),
            'family' => trim($_POST['family']), 'org' => trim($_POST['org']),
            'title' => trim($_POST['title']), 'group' => trim($_POST['group']),
            'tels' => array_map('trim', explode("\n", $_POST['tels'])),
            'emails' => array_map('trim', explode("\n", $_POST['emails'])),
        );
        if ($f['fn'] === '') $f['fn'] = trim($f['given'] . ' ' . $f['family']);
        $seed = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:" . $uid . "\r\nEND:VCARD\r\n";
        $body = vcard::rebuild($seed, $f);
        $href = rtrim($book, '/') . '/' . $uid . '.vcf';
        list($code) = dav::request('PUT', dav::abs($href), $body,
            array('Content-Type: text/vcard; charset=utf-8', 'If-None-Match: *'));
        $msg = ($code === 200 || $code === 201 || $code === 204)
            ? 'Created ' . $f['fn'] . '.' : 'Create failed (HTTP ' . $code . ').';
    }
}
if ($logged_in && $action === 'export'
    && isset($_SESSION['books'][(int)(isset($_GET['book']) ? $_GET['book'] : -1)])) {
    $book = $_SESSION['books'][(int)$_GET['book']]['href'];
    list($code, $cards) = dav::cards($book);
    header('Content-Type: text/vcard; charset=utf-8');
    header('Content-Disposition: attachment; filename="contacts.vcf"');
    /* Card text arrives via XML, which normalises line endings to
       LF; vCard wants CRLF, so convert every line ending back. */
    foreach ($cards as $c) {
        $text = str_replace(array("\r\n", "\r"), "\n", rtrim($c['vcard']));
        echo str_replace("\n", "\r\n", $text) . "\r\n";
    }
    exit;
}

/*
 * ---------------- page ----------------
 * Server-rendered HTML with one small inline script. The edit form
 * lives in a single native popover populated from the clicked
 * button's data-* attributes, so editing a
 * record at the bottom of a long list does not reload the page or
 * lose the scroll position. Search and group filter are plain GET
 * parameters applied while rendering.
 */
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
   . '<meta name="viewport" content="width=device-width, initial-scale=1">'
   . '<title>CardDAV admin</title><style>'
   . ':root{--bg:#f6f7f9;--card:#fff;--ink:#1c2430;--mut:#66707d;--line:#dde2e8;--acc:#2563eb;--acc-ink:#fff}'
   . '@media(prefers-color-scheme:dark){:root{--bg:#10141a;--card:#181e27;--ink:#e8edf4;--mut:#93a0b1;--line:#2a3342;--acc:#3b82f6}}'
   . '*{box-sizing:border-box}body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);color:var(--ink);margin:0;padding:1.2em}'
   . 'main{max-width:62em;margin:0 auto}h1{font-size:1.35em;margin:.2em 0 .6em;letter-spacing:.01em}'
   . 'h1 small{color:var(--mut);font-weight:400;font-size:.62em}'
   . '.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:1em 1.1em;margin:.8em 0}'
   . '.bar{display:flex;flex-wrap:wrap;gap:.8em;align-items:end}.bar label{margin:0}'
   . 'label{display:block;margin:.55em 0 .2em;color:var(--mut);font-size:.88em}'
   . 'input,textarea,select{font:inherit;color:var(--ink);background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:.45em .6em}'
   . 'input:focus,textarea:focus,select:focus{outline:2px solid var(--acc);outline-offset:1px}'
   . 'button{font:inherit;background:var(--acc);color:var(--acc-ink);border:0;border-radius:8px;padding:.5em 1.1em;cursor:pointer}'
   . 'button.danger{background:transparent;color:#dc2626;border:1px solid #dc2626}'
   . 'a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline}'
   . 'table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid var(--line);padding:.5em .6em;text-align:left;vertical-align:middle}'
   . 'th{color:var(--mut);font-size:.82em;text-transform:uppercase;letter-spacing:.06em}'
   . 'tr:hover td{background:var(--bg)}'
   . '.ava{display:inline-flex;width:2em;height:2em;border-radius:50%;background:var(--acc);color:#fff;align-items:center;justify-content:center;font-size:.8em;font-weight:600;margin-right:.6em;vertical-align:middle}'
   . '.chip{display:inline-block;background:var(--bg);border:1px solid var(--line);border-radius:99px;padding:.08em .6em;font-size:.82em;color:var(--mut)}'
   . '.msg{background:var(--card);border:1px solid var(--acc);border-radius:10px;padding:.6em .9em;margin:.6em 0}'
   . '.mut{color:var(--mut)}details summary{cursor:pointer;color:var(--acc)}'
   . '[popover]{background:var(--card);color:var(--ink);border:1px solid var(--line);border-radius:12px;padding:1em 1.2em;max-width:min(92vw,34em);max-height:88vh;overflow:auto}'
   . '[popover]::backdrop{background:rgba(0,0,0,.45)}'
   . '.editbtn{background:none;color:var(--acc);padding:0}'
   . '[popover] label{display:grid;grid-template-columns:9em 1fr;align-items:center;gap:.6em;margin:.45em 0}'
   . '[popover] label input,[popover] label textarea{width:100%}'
   . '.topbar{position:sticky;top:0;z-index:10;background:var(--bg);display:flex;flex-wrap:wrap;gap:.6em 1em;align-items:center;padding:.6em 0;border-bottom:1px solid var(--line);margin-bottom:.6em}'
   . '.topbar label{margin:0;display:flex;gap:.4em;align-items:center}'
   . '.topbar .spacer{flex:1}'
   . 'footer.statusbar{position:sticky;bottom:0;background:var(--bg);border-top:1px solid var(--line);padding:.5em 0;color:var(--mut);display:flex;gap:1em}'
   . '</style></head><body><main><h1>CardDAV admin <small>single-file contact administration</small></h1>';

if (!$logged_in) {
    /* Login failures show here; once signed in, messages live in the
       sticky footer status bar, which is always visible. */
    if ($msg !== '') echo '<div class="msg">' . h($msg) . '</div>';
    echo '<div class="card"><form method="post" action="?action=login">'
       . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
       . '<label>Username <input name="user" required autocomplete="username"></label>'
       . '<label>Password <input name="pass" type="password" required autocomplete="current-password"></label>'
       . '<p>Server: ' . h(DAV_BASE) . '</p>'
       . '<p><button>Sign in</button></p></form></div>';
    echo '</main></body></html>';
    exit;
}

$book_idx = isset($_GET['book']) ? (int)$_GET['book'] : 0;
if (!isset($_SESSION['books'][$book_idx])) $book_idx = 0;
/*
 * Fixed menu strip (sticky): address book, new contact, export,
 * sign out stay reachable while the contact list scrolls under it.
 */
echo '<div class="topbar">';
echo '<form method="get"><label>Address book <select name="book" onchange="this.form.submit()">';
foreach ($_SESSION['books'] as $i => $b) {
    echo '<option value="' . $i . '"' . ($i === $book_idx ? ' selected' : '') . '>' . h($b['name']) . '</option>';
}
echo '</select></label></form>';
echo '<button popovertarget="new-contact">New contact</button>';
echo '<a href="?action=export&amp;book=' . $book_idx . '">Export .vcf</a>';
echo '<span class="spacer"></span>';
echo '</div>';
echo '<div popover id="new-contact">'
   . '<form method="post" action="?action=create">'
   . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
   . '<input type="hidden" name="book" value="' . $book_idx . '">'
   . '<label>Display name <input name="fn" size="40"></label>'
   . '<label>Given name <input name="given"></label>'
   . '<label>Family name <input name="family"></label>'
   . '<label>Org <input name="org"></label>'
   . '<label>Title <input name="title"></label>'
   . '<label>Groups (comma separated) <input name="group"></label>'
   . '<label>Phones (one per line)<textarea name="tels" rows="2" cols="40"></textarea></label>'
   . '<label>Emails (one per line)<textarea name="emails" rows="2" cols="40"></textarea></label>'
   . '<p><button>Create</button> <button type="button" popovertarget="new-contact" popovertargetaction="hide">Cancel</button></p></form></div>';

list($code, $cards) = dav::cards($_SESSION['books'][$book_idx]['href']);
if ($code !== 207) {
    echo '<div class="msg">Could not list contacts (HTTP ' . $code . ').</div></main></body></html>';
    exit;
}

/*
 * Parse each card into a row array, collect the set of groups for the
 * filter dropdown, sort by family name then display name.
 */
$rows = array(); $groups = array();
foreach ($cards as $c) {
    $lines = vcard::lines($c['vcard']);
    $fn = vcard::get($lines, 'FN');
    $n = vcard::get($lines, 'N');
    $nparts = isset($n[0]) ? array_pad(explode(';', $n[0]), 5, '') : array('', '', '', '', '');
    $org = vcard::get($lines, 'ORG');
    $title = vcard::get($lines, 'TITLE');
    $cat = vcard::get($lines, 'CATEGORIES');
    $row = array(
        'href' => $c['href'], 'etag' => $c['etag'],
        'fn' => isset($fn[0]) ? $fn[0] : '(no name)',
        'family' => $nparts[0], 'given' => $nparts[1],
        'org' => isset($org[0]) ? $org[0] : '',
        'title' => isset($title[0]) ? $title[0] : '',
        'group' => isset($cat[0]) ? $cat[0] : '',
        'groups' => isset($cat[0]) && $cat[0] !== ''
            ? array_map('trim', explode(',', $cat[0])) : array(),
        'tels' => vcard::get($lines, 'TEL'),
        'emails' => vcard::get($lines, 'EMAIL'),
    );
    $rows[] = $row;
    foreach ($row['groups'] as $g) if ($g !== '') $groups[$g] = true;
}
usort($rows, function ($a, $b) { return strcasecmp($a['family'] . $a['fn'], $b['family'] . $b['fn']); });

$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$gf = isset($_GET['group']) ? $_GET['group'] : '';
echo '<form method="get"><input type="hidden" name="book" value="' . $book_idx . '">'
   . '<label>Search <input name="q" value="' . h($q) . '"></label>'
   . '<label>Group <select name="group"><option value="">all</option>';
foreach (array_keys($groups) as $g) {
    echo '<option' . ($g === $gf ? ' selected' : '') . '>' . h($g) . '</option>';
}
echo '</select></label> <button>Filter</button></form>';

echo '<div class="card"><table><tr><th>Name</th><th>Org</th><th>Group</th><th>Phone</th><th></th></tr>';
$shown = 0;
foreach ($rows as $r) {
    if ($gf !== '' && !in_array($gf, $r['groups'])) continue;
    if ($q !== '' && stripos($r['fn'] . ' ' . $r['org'] . ' ' . implode(' ', $r['tels']), $q) === false) continue;
    $shown++;
    $ini = strtoupper(substr($r['given'] !== '' ? $r['given'] : $r['fn'], 0, 1) . substr($r['family'], 0, 1));
    echo '<tr><td><span class="ava">' . h($ini) . '</span>' . h($r['fn']) . '</td><td>' . h($r['org']) . '</td>'
       . '<td>' . implode(' ', array_map(function ($g) {
             return '<span class="chip">' . h($g) . '</span>'; }, $r['groups'])) . '</td>'
       . '<td>' . h(isset($r['tels'][0]) ? $r['tels'][0] : '') . '</td>'
       . '<td><button class="editbtn" popovertarget="edit-contact"'
       . ' data-href="' . h($r['href']) . '" data-etag="' . h($r['etag']) . '"'
       . ' data-fn="' . h($r['fn']) . '" data-given="' . h($r['given']) . '"'
       . ' data-family="' . h($r['family']) . '" data-org="' . h($r['org']) . '"'
       . ' data-title="' . h($r['title']) . '" data-group="' . h($r['group']) . '"'
       . ' data-tels="' . h(implode("\n", $r['tels'])) . '"'
       . ' data-emails="' . h(implode("\n", $r['emails'])) . '"'
       . ' onclick="fillEdit(this)">edit</button></td></tr>';
}
echo '</table></div>';
/*
 * One edit popover for the whole page. The edit button carries the
 * contact in data-* attributes; fillEdit() copies them into the form
 * fields. This keeps one form in the DOM instead of one per contact.
 */
echo '<div popover id="edit-contact"><form method="post" action="?action=save&amp;book=' . $book_idx . '">'
   . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
   . '<input type="hidden" name="href" id="e-href"><input type="hidden" name="etag" id="e-etag">'
   . '<label>Display name <input name="fn" id="e-fn" size="40"></label>'
   . '<label>Given name <input name="given" id="e-given"></label>'
   . '<label>Family name <input name="family" id="e-family"></label>'
   . '<label>Org <input name="org" id="e-org"></label>'
   . '<label>Title <input name="title" id="e-title"></label>'
   . '<label>Groups (comma separated) <input name="group" id="e-group"></label>'
   . '<label>Phones (one per line)<textarea name="tels" id="e-tels" rows="3" cols="40"></textarea></label>'
   . '<label>Emails (one per line)<textarea name="emails" id="e-emails" rows="2" cols="40"></textarea></label>'
   . '<button>Save</button> <button type="button" popovertarget="edit-contact" popovertargetaction="hide">Cancel</button></form>'
   . '<form method="post" action="?action=delete&amp;book=' . $book_idx . '" '
   . 'onsubmit="return confirm(\'Delete this contact?\')">'
   . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
   . '<input type="hidden" name="href" id="d-href"><input type="hidden" name="etag" id="d-etag">'
   . '<button class="danger">Delete contact</button></form></div>';
echo '<script>function fillEdit(b){var d=b.dataset;'
   . '["href","etag","fn","given","family","org","title","group","tels","emails"].forEach(function(k){document.getElementById("e-"+k).value=d[k]||"";});'
   . 'document.getElementById("d-href").value=d.href;document.getElementById("d-etag").value=d.etag;}</script>';
echo '<footer class="statusbar"><span>' . $shown . ' of ' . count($rows) . ' contacts</span>'
   . ($msg !== '' ? '<span class="msg">' . h($msg) . '</span>' : '')
   . '<span class="spacer" style="flex:1"></span><span>' . h($_SESSION['user']) . '</span>'
   . '<form method="post" action="?action=logout" style="display:inline">'
   . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
   . '<button class="editbtn">sign out</button></form></footer>';
echo '</main></body></html>';
