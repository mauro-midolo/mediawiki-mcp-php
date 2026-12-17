<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** File metadata, history, downloads and uploads. */
final class FileTools extends ToolGroup
{
    private const CAT = 'files';
    private const CHUNK = 24576;

    /** Allowed upload/download types: extension => [MIME type, magic prefix]. SVG is intentionally absent. */
    public const TYPES = [
        'png' => ['image/png', "\x89PNG\r\n\x1a\n"],
        'jpeg' => ['image/jpeg', "\xff\xd8\xff"],
        'gif' => ['image/gif', 'GIF8'],
        'webp' => ['image/webp', 'RIFF'],
        'pdf' => ['application/pdf', '%PDF-'],
    ];

    public function __construct(private readonly Config $config, private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $file = Schema::title(255, 'File name with or without the File: prefix.');
        $maxDownload = $this->config->int('limits.max_download_bytes', 524288);
        $maxUpload = $this->config->int('limits.max_upload_bytes', 524288);
        $types = $this->types();
        $exts = implode(', ', array_map('strtoupper', $types));

        $this->tool(
            $r,
            self::CAT,
            'get-file',
            'File information',
            'Return file metadata, description and usages. Use the bare filename or File: prefix. Optional dataPart returns 24 KiB base64 chunks for local '
            . $exts . ' files up to ' . intdiv($maxDownload, 1024) . ' KiB.' . self::MORE,
            ['filename' => $file, 'dataPart' => Schema::int(1, max(1, (int)ceil($maxDownload / self::CHUNK)))] + $this->paging($this->max),
            ['filename'],
            $this->getFile(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::listOut(['title' => ['type' => 'string'],
            'file' => ['type' => 'object'],
            'description' => ['type' => 'string']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'list-files',
            'List files',
            'List uploaded files by name prefix or newest first, optionally filtered by MIME type.' . self::MORE,
            ['prefix' => Schema::title(), 'mime' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 100, 'pattern' => '^[a-z]+/[a-z0-9.+-]+$'],
                'sort' => Schema::enum(['name', 'timestamp'])] + $this->paging($this->max),
            [],
            $this->listFiles(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-file-history',
            'File history',
            'List the upload history (versions) of a file.' . self::MORE,
            ['filename' => $file] + $this->paging($this->max),
            ['filename'],
            $this->history(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-unused-files',
            'Unused files',
            'List files not used on any page (MediaWiki report).' . self::MORE,
            $this->paging($this->max),
            [],
            static fn (array $a, ToolContext $c) => $c->report('Unusedimages', $a),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'upload-file',
            'Upload file',
            'Upload a new ' . $exts . ' file up to ' . intdiv($maxUpload, 1024) . ' KiB. Use plain base64 without a data URI. Do not overwrite files.',
            ['filename' => Schema::title(), 'base64' => ['type' => 'string', 'minLength' => 4, 'maxLength' => (int)(ceil($maxUpload / 3) * 4)], 'reason' => Schema::reason()],
            ['filename', 'base64', 'reason'],
            $this->upload(...),
            Permissions::UPLOAD,
            ['legacy' => true,
            'output' => Schema::out(['result' => ['type' => 'string'],
            'filename' => ['type' => 'string']])]
        );
    }

    /** @return list<string> Configured extensions that are known and safe. */
    private function types(): array
    {
        $configured = array_map('strtolower', array_filter($this->config->array('limits.upload_types'), 'is_string'));
        $configured = array_map(static fn ($t) => $t === 'jpg' ? 'jpeg' : $t, $configured);
        return array_values(array_intersect(array_keys(self::TYPES), $configured)) ?: ['png', 'jpeg', 'pdf'];
    }

    private function getFile(array $a, ToolContext $c): array
    {
        $title = $c->titleIn($a['filename'], 6);
        $c->checkReadNamespace(6);
        return $c->paginate(['prop' => 'imageinfo|fileusage|revisions', 'titles' => $title,
            'iiprop' => 'url|size|mime|timestamp|sha1|user|mediatype', 'iilimit' => 1, 'fulimit' => $c->limit($a),
            'rvprop' => 'content', 'rvslots' => 'main'], (string)($a['cursor'] ?? ''), function (array $d, array $cont) use ($a, $c): array {
                $p = ToolContext::onePage($d['query'] ?? []);
                $info = $p['imageinfo'][0] ?? null;
                if ($p['ns'] !== 6 || !is_array($info)) {
                    throw new ToolError('File missing or inaccessible.');
                }
                $description = (string)($p['revisions'][0]['slots']['main']['content'] ?? '');
                preg_match('/^.{0,4000}/us', $description, $first);
                $extra = ['title' => $p['title'], 'file' => $info, 'description' => $first[0] ?? '',
                    'descriptionTruncated' => strlen($description) > strlen($first[0] ?? ''),
                    '__continue' => isset($cont['fucontinue']) ? ['continue' => '-||', 'fucontinue' => $cont['fucontinue']] : []];
                if (isset($a['dataPart'])) {
                    $extra['data'] = $this->bytes($c, $info, (int)$a['dataPart']);
                }
                return [$c->filterReadable((array)($p['fileusage'] ?? [])), $extra];
            });
    }

    /** @param array<string, mixed> $info */
    private function bytes(ToolContext $c, array $info, int $part): array
    {
        $url = (string)($info['url'] ?? '');
        $size = $info['size'] ?? 0;
        $max = $c->config->int('limits.max_download_bytes', 524288);
        $mimes = array_map(static fn ($t) => self::TYPES[$t][0], $this->types());
        if (!is_int($size) || $size < 1 || $size > $max || !in_array($info['mime'] ?? '', $mimes, true)) {
            throw new ToolError('Only ' . implode(', ', $this->types()) . ' files up to ' . intdiv($max, 1024) . ' KiB are supported.');
        }
        $api = parse_url($c->config->api());
        $prefix = $api['scheme'] . '://' . $api['host'] . (isset($api['port']) ? ':' . $api['port'] : '') . $c->config->string('images_path');
        $path = parse_url($url, PHP_URL_PATH);
        $extensions = ['png' => 'png', 'jpeg' => 'jpe?g', 'gif' => 'gif', 'webp' => 'webp', 'pdf' => 'pdf'];
        $extRe = implode('|', array_map(static fn ($t) => $extensions[$t], $this->types()));
        if (
            !is_string($path) || !str_starts_with($url, $prefix)
            || preg_match('~[?#\\\\]|(?:^|/)\.\.?(?:/|$)|[\x00-\x1f]~', rawurldecode($url))
            || !preg_match('/\.(?:' . $extRe . ')$/iD', $path)
        ) {
            throw new ToolError('Outside the configured local image directory. Request metadata only.');
        }
        $bytes = $c->api->download($url, $max);
        if (strlen($bytes) !== $size || !hash_equals(strtolower((string)($info['sha1'] ?? '')), sha1($bytes))) {
            throw new ToolError('File unavailable or changed. Fetch metadata again.');
        }
        $parts = (int)ceil($size / self::CHUNK);
        if ($part > $parts) {
            throw new ToolError('Part not found.');
        }
        return ['part' => $part, 'parts' => $parts, 'mimeType' => $info['mime'],
            'base64' => base64_encode(substr($bytes, ($part - 1) * self::CHUNK, self::CHUNK))];
    }

    private function listFiles(array $a, ToolContext $c): array
    {
        $c->checkReadNamespace(6);
        $sort = $a['sort'] ?? 'name';
        $params = ['list' => 'allimages', 'ailimit' => $c->limit($a), 'aiprop' => 'url|size|mime|timestamp|user', 'aisort' => $sort];
        if ($sort === 'timestamp') {
            $params['aidir'] = 'older';
            if (isset($a['prefix'])) {
                throw new ToolError('prefix can only be combined with sort=name.');
            }
        } elseif (isset($a['prefix'])) {
            $params['aiprefix'] = $c->stripNamespace($a['prefix'], 6);
        }
        if (isset($a['mime'])) {
            $params['aimime'] = $a['mime'];
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [array_map(
            static fn ($i) => array_intersect_key($i, array_flip(['name', 'title', 'ns', 'url', 'size', 'mime', 'timestamp', 'user'])),
            (array)($d['query']['allimages'] ?? [])
        ), []]);
    }

    private function history(array $a, ToolContext $c): array
    {
        $title = $c->titleIn($a['filename'], 6);
        $c->checkReadNamespace(6);
        return $c->paginate(['titles' => $title, 'prop' => 'imageinfo', 'iilimit' => $c->limit($a),
            'iiprop' => 'timestamp|user|comment|size|sha1|mime|url'], (string)($a['cursor'] ?? ''), static function (array $d): array {
                $p = ToolContext::onePage($d['query'] ?? []);
                if (isset($p['missing']) && empty($p['imageinfo'])) {
                    throw new ToolError('File missing or inaccessible.');
                }
                return [(array)($p['imageinfo'] ?? []), ['title' => $p['title']]];
            });
    }

    private function upload(array $a, ToolContext $c): array
    {
        $file = $a['filename'];
        $bytes = base64_decode($a['base64'], true);
        $max = $c->config->int('limits.max_upload_bytes', 524288);
        $extensions = ['png' => 'png', 'jpeg' => 'jpe?g', 'gif' => 'gif', 'webp' => 'webp', 'pdf' => 'pdf'];
        $extRe = implode('|', array_map(static fn ($t) => $extensions[$t], $this->types()));
        if (!preg_match('/^[\pL\pN _-]+\.(' . $extRe . ')$/iuD', $file, $m) || $bytes === false || $bytes === '' || strlen($bytes) > $max) {
            throw new ToolError('Invalid filename, format or size.');
        }
        $ext = strtolower($m[1]);
        $type = in_array($ext, ['jpg', 'jpeg'], true) ? 'jpeg' : $ext;
        [$mime, $magic] = self::TYPES[$type];
        if (!str_starts_with($bytes, $magic) || ($type === 'webp' && substr($bytes, 8, 4) !== 'WEBP')) {
            throw new ToolError('Invalid file signature.');
        }
        $c->requireWikiRights(Permissions::UPLOAD);
        return $c->writeResult('upload', ['filename' => $file, 'comment' => $c->reason($a),
            'file' => new \CURLStringFile($bytes, $file, $mime)]);
    }
}
