#!/usr/bin/env python3
"""Minimal mock CardDAV server for testing carddav_admin.php."""
import base64
from http.server import BaseHTTPRequestHandler, HTTPServer
from xml.sax.saxutils import escape

CARDS = {
    "/dav/addressbooks/demo/contacts/card1.vcf": (
        '"etag1"',
        "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Example;Alice;;;\r\nFN:Alice Example\r\n"
        "ORG:example org\r\nCATEGORIES:friends,example\r\nTEL;TYPE=CELL:+15550101001\r\n"
        "UID:keep-me-1\r\nPHOTO;ENCODING=b;TYPE=JPEG:/9j/abc\r\nEND:VCARD\r\n"),
    "/dav/addressbooks/demo/contacts/card2.vcf": (
        '"etag2"',
        "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Sample;Bob;;;\r\nFN:Bob Sample\r\n"
        "ORG:example org\r\nCATEGORIES:example\r\nTEL;TYPE=CELL:+15550101002\r\nEND:VCARD\r\n"),
}

def multistatus(inner):
    return ('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" '
            'xmlns:c="urn:ietf:params:xml:ns:carddav">' + inner + '</d:multistatus>')

class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def auth_ok(self):
        want = "Basic " + base64.b64encode(b"demo:secret").decode()
        return self.headers.get("Authorization") == want

    def reply(self, code, body="", ctype="application/xml"):
        b = body.encode()
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

    def do_PROPFIND(self):
        if not self.auth_ok():
            return self.reply(401, "no")
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length).decode()
        if "current-user-principal" in body:
            return self.reply(207, multistatus(
                "<d:response><d:href>/dav/</d:href><d:propstat><d:prop>"
                "<d:current-user-principal><d:href>/dav/principals/demo/</d:href>"
                "</d:current-user-principal></d:prop></d:propstat></d:response>"))
        if "addressbook-home-set" in body:
            return self.reply(207, multistatus(
                "<d:response><d:href>/dav/principals/demo/</d:href><d:propstat><d:prop>"
                "<c:addressbook-home-set><d:href>/dav/addressbooks/demo/</d:href>"
                "</c:addressbook-home-set></d:prop></d:propstat></d:response>"))
        return self.reply(207, multistatus(
            "<d:response><d:href>/dav/addressbooks/demo/</d:href><d:propstat><d:prop>"
            "<d:displayname>home</d:displayname><d:resourcetype><d:collection/>"
            "</d:resourcetype></d:prop></d:propstat></d:response>"
            "<d:response><d:href>/dav/addressbooks/demo/contacts/</d:href><d:propstat><d:prop>"
            "<d:displayname>contacts</d:displayname><d:resourcetype><d:collection/>"
            "<c:addressbook/></d:resourcetype></d:prop></d:propstat></d:response>"))

    def do_REPORT(self):
        if not self.auth_ok():
            return self.reply(401, "no")
        inner = ""
        for href, (etag, vcard) in CARDS.items():
            inner += ("<d:response><d:href>" + href + "</d:href><d:propstat><d:prop>"
                      "<d:getetag>" + escape(etag) + "</d:getetag>"
                      "<c:address-data>" + escape(vcard) + "</c:address-data>"
                      "</d:prop></d:propstat></d:response>")
        return self.reply(207, multistatus(inner))

    def do_GET(self):
        if self.path in CARDS:
            return self.reply(200, CARDS[self.path][1], "text/vcard")
        return self.reply(404, "no")

    def do_PUT(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length).decode()
        if self.path in CARDS and self.headers.get("If-Match") != CARDS[self.path][0]:
            return self.reply(412, "stale")
        CARDS[self.path] = ('"etag-new"', body)
        print("PUT", self.path)
        print(body)
        return self.reply(204)

    def do_DELETE(self):
        if self.path in CARDS:
            del CARDS[self.path]
            return self.reply(204)
        return self.reply(404, "no")

if __name__ == "__main__":
    HTTPServer(("127.0.0.1", 8765), H).serve_forever()
