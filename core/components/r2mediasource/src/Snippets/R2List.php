<?php

namespace R2MediaSource\Snippets;

use MODX\Revolution\modX;
use R2MediaSource\Api\FileInfo;
use R2MediaSource\Api\R2;
use R2MediaSource\Api\R2Exception;

/**
 * The r2List snippet: the files of one folder.
 *
 *   [[r2List? &source=`3` &folder=`downloads` &tpl=`fileRow` &extensions=`pdf,zip` &sortby=`modified` &sortdir=`desc`]]
 *
 * Properties: &source, &folder ('' for the root), &tpl (chunk; without it a
 * plain <ul> of links), &extensions (comma list), &sortby (name, modified,
 * size), &sortdir (asc, desc), &limit (0: all), &offset, &expires (private
 * sources), &outputSeparator, &toPlaceholder.
 *
 * Chunk placeholders, all HTML-escaped: name, path, url, size,
 * size_formatted, modified (Unix time), ext, idx (from 1).
 *
 * Folders are not listed, nor the source's skipFiles and skipExtensions.
 * Uses the listing cache, so repeated page views cost no requests. Private
 * sources need snippet_access, and the snippet should be called uncached.
 *
 * @internal the snippet's implementation; its properties are the interface
 */
final class R2List
{
    public static function run(modX $modx, array $p): string
    {
        if (trim((string)($p['source'] ?? '')) === '') {
            Log::once($modx, 'r2List', 'needs &source.');

            return '';
        }
        try {
            $files = R2::source($modx, trim((string)$p['source']));
            if (!$files->allowsSnippets()) {
                Log::once($modx, 'r2List', 'media source "' . $files->name() . '" is private and does not allow snippets (snippet_access).');

                return '';
            }
            $entries = $files->list(trim((string)($p['folder'] ?? ''), '/ '));
        } catch (R2Exception $e) {
            Log::once($modx, 'r2List', $e->getMessage());

            return '';
        }

        $skipped = $files->mediaSource()->apiSkipped();
        $extensions = array_filter(array_map(static fn ($e) => strtolower(trim($e, " .\t")), explode(',', (string)($p['extensions'] ?? ''))), 'strlen');
        $list = array_values(array_filter($entries, static fn ($e) => $e instanceof FileInfo
            && !in_array($e->name(), $skipped['names'], true)
            && !in_array($e->extension, $skipped['extensions'], true)
            && ($extensions === [] || in_array($e->extension, $extensions, true))));

        $sortby = in_array($p['sortby'] ?? '', ['name', 'modified', 'size'], true) ? $p['sortby'] : 'name';
        $desc = strtolower((string)($p['sortdir'] ?? 'asc')) === 'desc';
        usort($list, static function (FileInfo $a, FileInfo $b) use ($sortby, $desc): int {
            $cmp = match ($sortby) {
                'modified' => ($a->lastModified ?? 0) <=> ($b->lastModified ?? 0),
                'size' => $a->size <=> $b->size,
                default => strcmp(mb_strtolower($a->name(), 'UTF-8'), mb_strtolower($b->name(), 'UTF-8')),   // as the manager sorts
            } ?: strcmp($a->path, $b->path);

            return $desc ? -$cmp : $cmp;
        });
        $list = array_slice($list, max(0, (int)($p['offset'] ?? 0)), (int)($p['limit'] ?? 0) > 0 ? (int)$p['limit'] : null);

        $expires = (int)($p['expires'] ?? 0) ?: $files->mediaSource()->getConfig()->signedUrlTtl;
        $tpl = trim((string)($p['tpl'] ?? ''));
        $rows = [];
        foreach ($list as $i => $file) {
            try {
                $url = $files->isPrivate() ? $files->signedUrl($file->path, $expires) : $files->url($file->path);
            } catch (R2Exception $e) {
                Log::once($modx, 'r2List', $e->getMessage());
                continue;
            }
            $ph = array_map(static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
                'name' => $file->name(),
                'path' => $file->path,
                'url' => $url,
                'size' => $file->size,
                'size_formatted' => self::formatSize($file->size),
                'modified' => $file->lastModified ?? '',
                'ext' => $file->extension,
                'idx' => $i + 1,
            ]);
            $rows[] = $tpl !== ''
                ? (string)$modx->getChunk($tpl, $ph)
                : '<li><a href="' . $ph['url'] . '">' . $ph['name'] . '</a></li>';
        }

        $output = $tpl !== ''
            ? implode((string)($p['outputSeparator'] ?? "\n"), $rows)
            : ($rows ? '<ul class="r2-list">' . implode('', $rows) . '</ul>' : '');
        $placeholder = trim((string)($p['toPlaceholder'] ?? ''));
        if ($placeholder !== '') {
            $modx->setPlaceholder($placeholder, $output);

            return '';
        }

        return $output;
    }

    public static function formatSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $size = (float)$bytes;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return ($i === 0 ? (string)$bytes : number_format($size, $size < 10 ? 1 : 0)) . ' ' . $units[$i];
    }
}
