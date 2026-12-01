<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\Input;

final class Xml
{
    public const DECLARATION = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    public const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    public const NS_C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

    public const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    public const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** Text or attribute value, safe to place in XML. Forbidden characters are removed here too, whatever the source. */
    public static function esc(string $text): string
    {
        return htmlspecialchars(Input::clean($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
