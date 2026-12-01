<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

/** The organisation's report look, shared by the three writers. */
final class Brand
{
    public const RED = 'BE1F24';

    public const INK = '231F20';

    public const GREY = '6D6E71';

    public const LINE = 'D9D9D9';

    public const PANEL = 'F2F2F2';

    public const STRIPE = 'F7F4F4';

    public const TOTAL = 'F6E3E4';

    public const WHITE = 'FFFFFF';

    /** Not embedded in the files; Office substitutes its fallback where it is not installed. */
    public const FONT = 'Somar Sans';

    public const FALLBACK = 'Arial';

    /** Series and slice colours, in order of use. */
    public const PALETTE = ['BE1F24', '58595B', 'E58A8D', 'B1B3B6', '7A1418', 'F2C4C6', '2F2F31', 'D1565A', '8C8E91', '9E1A1E', 'DCDDDE', '4D0D0F'];

    /**
     * The Hope Center mark, cut out of the letterhead image that already ships with the site. The image is stored whole
     * and cropped by the document (thousandths of a percent from each side).
     */
    private const LOGO_FILE = 'assets/brand/checklist-header.png';

    public const LOGO_CROP = ['l' => 4200, 't' => 24200, 'r' => 78700, 'b' => 40800];

    /** Width divided by height of the cropped mark. */
    public const LOGO_RATIO = 2.85;

    /** The image bytes, or null when the file is not there: the report is then built without a logo. */
    public static function logo(): ?string
    {
        $path = public_path(self::LOGO_FILE);

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public static function cropXml(): string
    {
        $crop = '';
        foreach (self::LOGO_CROP as $side => $value) {
            $crop .= ' '.$side.'="'.$value.'"';
        }

        return '<a:srcRect'.$crop.'/>';
    }
}
