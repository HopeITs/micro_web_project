{{-- The small drawings of the staff guide. Classes take the site's own colour tokens (resources/css/modules/guide.css), so light and dark follow by themselves. No real screen or data is shown. --}}
@props(['name'])
@php
    $box = fn (float $x, float $y, float $w, float $h, string $class = 'p', float $r = 2) => "<rect x=\"$x\" y=\"$y\" width=\"$w\" height=\"$h\" rx=\"$r\" class=\"$class\"/>";
    $dot = fn (float $x, float $y, float $r, string $class = 'l') => "<circle cx=\"$x\" cy=\"$y\" r=\"$r\" class=\"$class\"/>";
    $path = fn (string $d, string $class = 's') => "<path d=\"$d\" class=\"$class\"/>";
    $tick = fn (float $x, float $y, string $class = 'sw') => "<path d=\"m$x $y 3 3 6-6\" class=\"$class\"/>";
    // An old Windows program, a page of the site, and a phone.
    $window = fn (string $inside) => $box(8, 8, 184, 104, 'p', 3).'<path d="M8 11a3 3 0 0 1 3-3h178a3 3 0 0 1 3 3v9H8z" class="m"/><path d="M172 11.500h5M180 11.500h5" class="sw"/>'.$box(14, 24, 20, 4, 'l', 1).$box(38, 24, 20, 4, 'l', 1).$box(62, 24, 20, 4, 'l', 1).$inside;
    $site = fn (string $inside) => $box(8, 8, 184, 104, 'p', 9).'<path d="M164 8h19a9 9 0 0 1 9 9v86a9 9 0 0 1-9 9h-19z" class="c"/>'.$box(169, 15, 18, 7, 'r', 3).implode('', array_map(fn ($y) => $box(171, $y, 16, 3, 'l', 1.5), [30, 39, 48, 57, 66])).$inside;
    $phone = fn (float $x, float $y, float $w, float $h, string $inside) => $box($x, $y, $w, $h, 'k', 8).$box($x + 3, $y + 3, $w - 6, $h - 6, 'f', 5).$inside;
    $row = fn (float $y, string $state) => $box(20, $y, 24, 8, $state, 4).$box(104, $y, 50, 4, 'l', 2).$box(120, $y + 6, 34, 3, 'c', 1.5);

    $combos = '';
    foreach ([34, 50, 66, 82] as $y) {
        foreach ([14, 74, 134] as $x) {
            $combos .= $box($x, $y, 52, 10, 'w', 1).$path('m'.($x + 4).' '.($y + 4).' 2 2 2-2');
        }
    }
    $grid = fn (float $top, int $rows) => implode('', array_map(fn ($i) => implode('', array_map(fn ($c) => $box(14 + $c * 29, $top + $i * 9, 27, 7, $i === 0 ? 'm' : 'w', 0), range(0, 5))), range(0, $rows - 1)));

    $pics = [
        // Everyday tasks, before and after (200 x 120)
        'find-old' => $window($combos.$box(14, 98, 30, 9, 'm', 1)),
        'find-new' => $site($box(20, 18, 134, 18, 'f so', 9).$dot(143, 27, 4, 's').$path('m146 30 3 3').$box(72, 25, 62, 4, 'k', 2).$box(24, 22, 24, 10, 'r', 5).$row(48, 'y').$row(66, 'y').$row(84, 'y')),
        'day-old' => $window($grid(34, 8)),
        'day-new' => $site($box(20, 18, 134, 26, 'rs', 6).$dot(142, 31, 7, 'r').$path('M142 27v4l3 2', 'sw').$box(78, 25, 52, 4, 'k', 2).$box(94, 33, 36, 3, 'l', 1.5).$box(26, 26, 26, 10, 'r', 5).$box(20, 50, 64, 24, 'f so', 6).$box(90, 50, 64, 24, 'f so', 6).$box(20, 80, 64, 24, 'f so', 6).$box(90, 80, 64, 24, 'f so', 6).$dot(76, 62, 4, 'y').$dot(146, 62, 4, 'b').$dot(76, 92, 4, 'g').$dot(146, 92, 4, 'g').$box(34, 60, 34, 4, 'l').$box(104, 60, 34, 4, 'l').$box(34, 90, 34, 4, 'l').$box(104, 90, 34, 4, 'l')),
        'visit-old' => $phone(146, 22, 40, 76, $box(154, 34, 24, 5, 'l').$box(154, 46, 24, 5, 'l').$box(154, 58, 24, 5, 'l').$box(154, 78, 24, 9, 'b', 2)).$path('M136 60h-22m6-6-6 6 6 6').$path('M100 46a14 14 0 1 0 2 14m0-16v8h-8', 's').$path('M70 60H58m6-6-6 6 6 6').$box(8, 36, 46, 34, 'k', 2).$box(11, 39, 40, 28, 'w', 0).$box(14, 43, 34, 4, 'm', 0).$box(14, 50, 34, 4, 'l', 0).$box(14, 57, 34, 4, 'l', 0).$box(24, 70, 14, 6, 'm', 0).$box(16, 76, 30, 4, 'm', 1),
        'visit-new' => $phone(72, 4, 62, 112, $box(80, 14, 46, 7, 'rs', 3).$box(80, 27, 46, 10, 'f so', 3).$box(80, 42, 46, 10, 'f so', 3).$dot(85, 62, 3.5, 'g').$box(93, 60, 33, 4, 'l').$dot(85, 73, 3.5, 'f so').$box(93, 71, 33, 4, 'l').$box(80, 86, 46, 16, 'r', 5).$path('M103 99V90m-4 4 4-4 4 4', 'sw')).$path('M26 48a22 22 0 0 1 28 0M32 56a13 13 0 0 1 16 0M40 64h.01').$path('m24 38 32 32', 'sr').$path('M156 56a22 22 0 0 1 28 0M162 64a13 13 0 0 1 16 0M170 72h.01', 'sg'),
        'paper-old' => $box(30, 10, 78, 100, 'f so', 2).implode('', array_map(fn ($y) => $path("M40 {$y}h58", 'dash'), [34, 46, 58, 70, 82])).$box(52, 18, 34, 5, 'l').$path('m126 92 6-20 34-34 14 14-34 34z', 'm').$path('m126 92 6-20 14 14z', 'k').$path('m160 44 14 14', 'sw'),
        'paper-new' => $box(44, 46, 112, 48, 'k', 7).$box(62, 24, 76, 30, 'm', 2).$box(58, 6, 84, 58, 'f so', 2).$dot(130, 18, 5, 'r').$box(72, 16, 48, 5, 'k').$box(84, 30, 50, 4, 'l').$box(68, 30, 12, 4, 'b').$box(96, 40, 38, 4, 'l').$box(68, 40, 24, 4, 'b').$box(78, 50, 56, 4, 'l').$dot(60, 80, 3, 'g').$dot(70, 80, 3, 'w').$box(58, 90, 84, 20, 'f so', 2).$box(70, 98, 60, 4, 'l'),
        'item-old' => $window($grid(34, 7).$box(14, 100, 26, 8, 'g', 1).$box(42, 100, 26, 8, 'm', 1).$box(70, 100, 26, 8, 'm', 1).$box(98, 100, 26, 8, 'm', 1)),
        'item-new' => $site($box(20, 20, 134, 80, 'f so', 8).$path('m124 44 20-10 0 24-20 10-20-10V34z', 'y').$path('m104 34 20 10 20-10M124 44v24').$path('M92 50H62a13 13 0 0 0 0 26h26m-22-34-8 8 8 8', 'sr').$dot(140, 86, 7, 'g').$tick(135.5, 86).$box(66, 84, 62, 4, 'l')),

        // What changed (120 x 80)
        'device' => $box(10, 12, 70, 44, 'k', 4).$box(13, 15, 64, 38, 'f', 2).$box(18, 20, 30, 5, 'r').$box(18, 30, 54, 4, 'l').$box(18, 38, 40, 4, 'l').$box(34, 56, 22, 6, 'm', 0).$box(26, 62, 38, 4, 'm').$phone(78, 24, 30, 50, $box(84, 32, 18, 5, 'r').$box(84, 42, 18, 4, 'l').$box(84, 50, 18, 4, 'l').$box(84, 58, 12, 4, 'l')),
        'ask' => $path('M18 14h84a8 8 0 0 1 8 8v22a8 8 0 0 1-8 8H52L38 64V52H18a8 8 0 0 1-8-8V22a8 8 0 0 1 8-8z', 'f so').$dot(92, 31, 7, 's').$path('m97 36 6 6').$box(42, 24, 38, 5, 'k').$box(54, 34, 26, 5, 'r').$box(20, 34, 30, 5, 'y'),
        'agenda' => $box(16, 12, 62, 58, 'f so', 6).'<path d="M16 18a6 6 0 0 1 6-6h50a6 6 0 0 1 6 6v8H16z" class="r"/>'.$path('M30 8v8M64 8v8').implode('', array_map(fn ($i) => $box(23 + ($i % 4) * 13, 33 + intdiv($i, 4) * 12, 8, 7, [2 => 'b', 5 => 'g', 7 => 'y', 8 => 'g'][$i] ?? 'c', 2), range(0, 11))).$box(88, 48, 6, 22, 'g').$box(97, 36, 6, 34, 'g').$path('M84 32h24', 'sr').$box(106, 56, 6, 14, 'y'),
        'papers' => $box(42, 8, 46, 60, 'm', 2).$box(34, 12, 46, 60, 'f so', 2).$box(46, 19, 28, 4, 'k').$box(54, 29, 20, 4, 'l').$box(40, 29, 11, 4, 'b').$box(60, 38, 14, 4, 'l').$box(40, 38, 17, 4, 'b').$box(50, 47, 24, 4, 'l').$dot(48, 62, 5, 'rs').$path('M58 63c4-6 5 4 9-1s4 2 8 0'),
        'queue' => $path('M30 14v30M18 20h24M18 20l-7 15h14zM42 20l-7 15h14zM22 46h16').implode('', array_map(fn ($i) => $box(58, 12 + $i * 20, 52, 16, 'f so', 4).$dot(103, 20 + $i * 20, 3, ['r', 'y', 'l'][$i]).$box(76, 18 + $i * 20, 22, 4, 'l').$box(62, 16 + $i * 20, 10, 8, $i === 0 ? 'r' : 'c'), [0, 1, 2])).$path('M10 56h22v12H10zM32 60h8l4 4v4H32z', 'b').$dot(17, 69, 3, 'k').$dot(37, 69, 3, 'k'),
        'money' => $path('M62 14h40a6 6 0 0 1 6 6v20a6 6 0 0 1-6 6H84l-10 9v-9H62a6 6 0 0 1-6-6V20a6 6 0 0 1 6-6z', 'rs').$path('M82 21v12M82 39v.1', 'sr').$path('M14 58v8c0 3 7 5 15 5s15-2 15-5v-8', 'y').$path('M14 48v8c0 3 7 5 15 5s15-2 15-5v-8', 'f so').'<ellipse cx="29" cy="47" rx="15" ry="5" class="y"/>'.$box(56, 64, 52, 5, 'c').$box(78, 64, 30, 5, 'g'),
        'map' => $path('m10 20 24-8 26 8 24-8v48l-24 8-26-8-24 8z', 'f so').$path('M34 12v48M60 20v48').$path('M46 46s9-9 9-16a9 9 0 0 0-18 0c0 7 9 16 9 16z', 'r').$dot(46, 30, 3, 'w').$path('M72 40s6-6 6-11a6 6 0 0 0-12 0c0 5 6 11 6 11z', 'b').$dot(96, 54, 15, 'f so').$path('M85 60a12 12 0 1 1 22 0', 'sg').$path('m96 58 6-8'),
        'id' => $box(10, 20, 54, 36, 'f so', 4).$dot(25, 34, 6, 'm').$path('M15 50a10 8 0 0 1 20 0z', 'm').$box(40, 29, 18, 4, 'k').$box(40, 37, 18, 4, 'l').$box(40, 45, 12, 4, 'l').$path('M5 26V14h12M69 26V14H57M5 50v12h12M69 50v12H57', 'sr').$path('M74 38h10m-4-4 4 4-4 4').$box(90, 16, 22, 10, 'gs', 3).$box(90, 33, 22, 10, 'gs', 3).$box(90, 50, 22, 10, 'gs', 3).$tick(96, 21, 'sg').$tick(96, 38, 'sg').$tick(96, 55, 'sg'),
        'undo' => implode('', array_map(fn ($i) => $box(56, 12 + $i * 20, 54, 16, 'f so', 4).$box(94, 15 + $i * 20, 10, 10, 'r', 2).$tick(95, 20 + $i * 20).$box(64, 18 + $i * 20, 24, 4, 'l'), [0, 1, 2])).$path('M20 30h16a12 12 0 0 1 0 24H22m6-32-8 8 8 8', 'sr'),
        'cities' => implode('', array_map(fn ($c) => $box($c[0], $c[1], $c[2], 72 - $c[1], $c[3], 1).$box($c[0] + 4, $c[1] + 6, 4, 4, 'w', 0).$box($c[0] + 11, $c[1] + 6, 4, 4, 'w', 0).$box($c[0] + 4, $c[1] + 15, 4, 4, 'w', 0).$box($c[0] + 11, $c[1] + 15, 4, 4, 'w', 0), [[10, 42, 19, 'm'], [31, 30, 19, 'b'], [70, 30, 19, 'y'], [91, 42, 19, 'g'], [50, 36, 20, 'k']])).$dot(60, 14, 7, 'r').$path('M56 24 42 28M64 24l14 4M52 20l-30 18M68 20l30 18'),
        'follow' => $path('M14 40h92').$dot(104, 40, 9, 'g').$tick(99.5, 40).$dot(76, 40, 9, 'g').$tick(71.5, 40).$dot(46, 40, 12, 'r').$path('M46 33v7l4 3', 'sw').$dot(16, 40, 8, 'f so').$box(28, 60, 36, 9, 'rs', 4).$box(34, 63, 24, 3, 'r').$box(66, 56, 20, 4, 'c').$box(95, 56, 18, 4, 'c'),
        'stats' => $box(12, 46, 12, 24, 'm').$box(28, 34, 12, 36, 'b').$box(44, 18, 12, 52, 'r').$path('M8 71h54').$path('m52 30 4 14 3-5 6-1z', 'k').$box(74, 12, 38, 56, 'f so', 4).implode('', array_map(fn ($i) => $dot(104, 22 + $i * 12, 3, 'r').$box(80, 20 + $i * 12, 19, 4, 'l'), [0, 1, 2, 3])),
        'visits' => $phone(40, 5, 40, 70, $box(47, 14, 26, 5, 'r').implode('', array_map(fn ($i) => $box(65, 25 + $i * 11, 8, 8, $i < 2 ? 'g' : 'c', 2).$box(47, 27 + $i * 11, 14, 4, 'l'), [0, 1, 2])).$box(47, 60, 26, 8, 'b', 3)).$path('M10 34a14 14 0 0 1 18 0M14 40a8 8 0 0 1 10 0M19 46h.01').$path('m8 26 22 24', 'sr').$path('M102 56s8-9 8-15a8 8 0 0 0-16 0c0 6 8 15 8 15z', 'y').$dot(102, 41, 3, 'w'),
        'roles' => $path('M60 8 36 17v19c0 16 11 26 24 32 13-6 24-16 24-32V17z', 'rs').$path('M60 8v60c13-6 24-16 24-32V17z', 'r').$path('M52 36v-5a8 8 0 0 1 16 0v5').$box(48, 36, 24, 17, 'k', 3).$dot(60, 44, 2.5, 'w').$dot(16, 30, 7, 'b').$path('M5 52a11 10 0 0 1 22 0z', 'b').$dot(104, 30, 7, 'g').$path('M93 52a11 10 0 0 1 22 0z', 'g'),
        'language' => $box(12, 12, 52, 40, 'r', 8).$path('M50 52v10l10-10z', 'r').'<text x="38" y="40" class="tw" text-anchor="middle">ع</text>'.$box(56, 30, 52, 36, 'f so', 8).'<text x="82" y="56" class="tk" text-anchor="middle">A</text>',
        // Three places to remember, and the phone
        'today' => $box(18, 14, 84, 54, 'f so', 8).$box(26, 22, 68, 14, 'rs', 4).$dot(87, 29, 4, 'r').$box(50, 27, 30, 4, 'k').$box(26, 42, 31, 18, 'c', 4).$box(63, 42, 31, 18, 'c', 4).$dot(50, 51, 3, 'y').$dot(87, 51, 3, 'g'),
        'new' => $box(34, 10, 52, 22, 'r', 8).$path('M60 15v12M54 21h12', 'sw').$box(24, 38, 72, 32, 'f so', 6).$box(50, 44, 38, 4, 'l').$box(58, 52, 30, 4, 'l').$box(46, 60, 42, 4, 'l'),
        'search' => $box(10, 24, 100, 26, 'f so', 13).$dot(94, 36, 5, 's').$path('m98 40 4 4').$box(44, 34, 40, 5, 'k').$path('M36 30v14', 'sr').$box(28, 56, 64, 6, 'c').$box(40, 66, 52, 5, 'c'),
        'install' => $phone(42, 5, 36, 70, $box(50, 22, 20, 20, 'r', 5).$path('M60 27v10m-4-4 4 4 4-4', 'sw').$box(50, 50, 8, 8, 'c').$box(62, 50, 8, 8, 'c')),
    ];
    $wide = str_ends_with($name, '-old') || str_ends_with($name, '-new');
@endphp
<svg {{ $attributes->class(['gd-pic']) }} viewBox="0 0 {{ $wide ? '200 120' : '120 80' }}" aria-hidden="true" focusable="false">{!! $pics[$name] !!}</svg>
