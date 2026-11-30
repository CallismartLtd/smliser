# Changelog

## 1.0.0

First release, extracted from Smart License Server's `SmartLicenseServer\Email`
(`Mailer`, `EmailMessage`, `EmailResponse` and the providers) into the
`Callismart\MailClient` namespace.

SMTP changes compared with the extracted code:

- Falls back to `HELO` when a server rejects `EHLO`.
- Reads replies with no text (`250`), accepts any 2xx for `MAIL`/`RCPT`/end of
  data (`251` included), and reads reply lines of any length.
- AUTH PLAIN sends an empty authzid; adds CRAM-MD5 and XOAUTH2 and an
  `auth_mechanism` setting; passwords are no longer trimmed.
- `tls` on port 465 now means implicit TLS instead of hanging on STARTTLS.
- New `tls_verify`, `tls_ca_file`, `tls_peer_name` and `tls_legacy` settings;
  TLS errors now say what OpenSSL reported.
- Header values can no longer inject headers; display names, subjects and file
  names are encoded (RFC 2047/2231) and folded; plain-text line breaks are kept.
- Writes all of a large message over TLS (partial writes are retried).
- `EmailTransportException::is_transient()` and `get_smtp_code()`; a rejected
  transaction is reset with `RSET` and the connection is reused.
- An HTML-only message is sent as a single `text/html` part.
