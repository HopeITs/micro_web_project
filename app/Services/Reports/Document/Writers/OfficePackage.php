<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use LogicException;
use RuntimeException;
use ZipArchive;

/**
 * An Office Open XML package: parts, their content types and the relationships between them. The content types list and
 * every .rels part are generated from what was added, so they cannot disagree with the files in the zip.
 */
final class OfficePackage
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    private const OFFICE = 'application/vnd.openxmlformats-officedocument.';

    /** @var array<string, string> part name => bytes */
    private array $parts = [];

    /** @var array<string, string> part name => content type, for parts whose extension does not say it */
    private array $overrides = [];

    /** @var array<string, string> extension => content type */
    private array $defaults = [
        'rels' => 'application/vnd.openxmlformats-package.relationships+xml',
        'xml' => 'application/xml',
    ];

    /** @var array<string, list<array{string, string}>> source part ('' is the package) => [type, target part] */
    private array $relations = [];

    /** @param  string|null  $type  the part's content type below "application/vnd.openxmlformats-officedocument.", e.g. "theme+xml" */
    public function add(string $name, string $content, ?string $type = null): void
    {
        if (isset($this->parts[$name])) {
            throw new LogicException('Part added twice: '.$name);
        }
        $this->parts[$name] = $content;
        if ($type !== null) {
            $this->overrides[$name] = self::OFFICE.$type;
        }
    }

    public function addDefault(string $extension, string $contentType): void
    {
        $this->defaults[$extension] = $contentType;
    }

    /** Links a part to another and returns the relationship id to write in the source part. */
    public function relate(string $source, string $type, string $target): string
    {
        $this->relations[$source][] = [str_contains($type, '://') ? $type : self::REL.$type, $target];

        return 'rId'.count($this->relations[$source]);
    }

    /** The core and application properties every Office file carries. */
    public function addProperties(string $title, string $language): void
    {
        $this->add('docProps/core.xml', Xml::DECLARATION.'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.Xml::esc($title).'</dc:title><dc:creator>Micro Projects</dc:creator><dc:language>'.$language.'</dc:language>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.gmdate('Y-m-d\TH:i:s\Z').'</dcterms:created></cp:coreProperties>');
        $this->overrides['docProps/core.xml'] = 'application/vnd.openxmlformats-package.core-properties+xml';
        $this->add('docProps/app.xml', Xml::DECLARATION.'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Micro Projects</Application></Properties>', 'extended-properties+xml');
        $this->relate('', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml');
        $this->relate('', 'extended-properties', 'docProps/app.xml');
    }

    public function toString(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ooxml');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The report file could not be created.');
        }
        try {
            $types = Xml::DECLARATION.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
            foreach ($this->defaults as $extension => $type) {
                $types .= '<Default Extension="'.$extension.'" ContentType="'.$type.'"/>';
            }
            foreach ($this->overrides as $name => $type) {
                $types .= '<Override PartName="/'.$name.'" ContentType="'.$type.'"/>';
            }
            $zip->addFromString('[Content_Types].xml', $types.'</Types>');

            foreach ($this->relations as $source => $relations) {
                $source = (string) $source;
                $xml = Xml::DECLARATION.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
                foreach ($relations as $i => [$type, $target]) {
                    if (! isset($this->parts[$target]) || ($source !== '' && ! isset($this->parts[$source]))) {
                        throw new LogicException('Relationship between missing parts: '.$source.' -> '.$target);
                    }
                    $xml .= '<Relationship Id="rId'.($i + 1).'" Type="'.$type.'" Target="'.self::relative($source, $target).'"/>';
                }
                $directory = $source === '' ? '' : dirname($source).'/';
                $zip->addFromString($directory.'_rels/'.($source === '' ? '' : basename($source)).'.rels', $xml.'</Relationships>');
            }

            foreach ($this->parts as $name => $content) {
                $zip->addFromString($name, $content);
            }
            if (! $zip->close()) {
                throw new RuntimeException('The report file could not be completed.');
            }

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private static function relative(string $source, string $target): string
    {
        $from = $source === '' ? [] : array_slice(explode('/', $source), 0, -1);
        $to = explode('/', $target);
        while ($from !== [] && count($to) > 1 && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return str_repeat('../', count($from)).implode('/', $to);
    }
}
