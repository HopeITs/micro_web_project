<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

/** Hard upper bounds of one report document, so a file can always be built in one request. */
final class Limits
{
    public const PAGES = 80;

    public const ELEMENTS_PER_PAGE = 12;

    /** Titles and subtitles, in characters. */
    public const TITLE = 200;

    /** Table headers and cells, card labels, chart categories and series names, in characters. */
    public const LABEL = 300;

    /** One paragraph, bullet or note, in characters. */
    public const PARAGRAPH = 4000;

    /** Paragraphs plus bullets of one text element. */
    public const TEXT_BLOCKS = 40;

    public const NUMBERS = 500;

    public const CARDS = 12;

    public const TABLE_COLUMNS = 16;

    public const TABLE_ROWS = 2000;

    public const CATEGORIES = 60;

    public const PIE_CATEGORIES = 24;

    public const SERIES = 12;

    public const CHARTS = 60;

    /** Tables and charts together (one worksheet each). */
    public const DATA_ELEMENTS = 200;

    /** Table cells plus chart points of the whole document. */
    public const CELLS = 60000;

    /** All text of the whole document, in characters. */
    public const CHARACTERS = 1_000_000;

    /** Largest magnitude a number may have: Excel keeps 15 significant digits. */
    public const NUMBER = 1.0e15;

    /** Slides one presentation may grow to when long tables and texts are split. */
    public const SLIDES = 600;
}
