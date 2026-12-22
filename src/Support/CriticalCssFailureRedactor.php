<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Support\Str;

/**
 * Takes what a browser or the generator worker says about a failed capture and removes what must
 * not reach a run message, a log line or a queued job: addresses (which carry paths, tokens and
 * private hosts), credentials, cookies and signatures.
 */
final class CriticalCssFailureRedactor
{
    /** A word in a key that marks its value as secret. */
    private const string SECRET_KEY = '(?:token|secret|password|passwd|api[_-]?key|signature|authorization|cookie)';

    /** A host name, `localhost` or an IPv4 address. A file name such as `capture.js:42` is not a host. */
    private const string HOST = '(?:localhost|(?:[a-z0-9-]+\.)+(?!(?:js|mjs|cjs|ts|css|json|php|html|map|md|txt|log)\b)[a-z]{2,}|(?:\d{1,3}\.){3}\d{1,3})';

    public function redact(string $message): string
    {
        $redacted = $message;

        foreach ([
            // Headers that carry credentials hold everything to the end of the line, such as
            // `Cookie: a=b; c=d`, so the rest of the line goes.
            ['~\b(Proxy-Authorization|Authorization|Set-Cookie|Cookie)(\s*:\s*)[^\r\n]*~i', '$1$2[redacted]'],
            // Any scheme (http, https, ws, wss, ftp) with its credentials, host, path and query.
            ['~\b[a-z][a-z0-9+.-]*://[^\s"\'<>]+~i', '[url redacted]'],
            // No scheme: `//host/path`, or a host with a port, path or query.
            ['~(?<![\w.@-])//[^\s"\'<>]+~', '[url redacted]'],
            ['~(?<![\w.@/-])(?:[^\s/@"\'<>]+@)?' . self::HOST . '(?::\d+(?:[/?#][^\s"\'<>]*)?|[/?#][^\s"\'<>]*)~i', '[url redacted]'],
            ['~\b(Bearer|Basic)\s+[^\s,;]+~i', '$1 [redacted]'],
            // A secret key, bare or quoted, with a quoted or unquoted value: `access_token=x`,
            // `"client_secret": "x y"`, `X-Amz-Signature=x`. The key starts at a word boundary, so
            // a long run of word characters is scanned once rather than from every character in it,
            // and a value an earlier pass already redacted is left alone.
            ['~(?<![\w.-])(["\']?)([\w.-]*' . self::SECRET_KEY . '[\w.-]*)\1\s*[:=]\s*(?!\[(?:url )?redacted\])(?:"[^"]*"|\'[^\']*\'|[^\s,;&"\'}\]]+)~i', '$2=[redacted]'],
        ] as [$pattern, $replacement]) {
            $redacted = preg_replace($pattern, $replacement, $redacted) ?? '';
        }

        return Str::limit(trim($redacted), 1_000, '...');
    }
}
