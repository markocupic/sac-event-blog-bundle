<?php

declare(strict_types=1);

/*
 * This file is part of SAC Event Blog Bundle.
 *
 * (c) Marko Cupic <m.cupic@gmx.ch>
 * @license GPL-3.0-or-later
 * For the full copyright and license information,
 * please view the LICENSE file that was distributed with this source code.
 * @link https://github.com/markocupic/sac-event-blog-bundle
 */

namespace Markocupic\SacEventBlogBundle\Tests\Util;

use Markocupic\SacEventBlogBundle\Util\ImageMetaEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageMetaEncoderTest extends TestCase
{
    /**
     * @dataProvider provideValues
     */
    #[DataProvider('provideValues')]
    public function testEncodesTheValueTheContaoWay(string $input, string $encoded, string $decoded): void
    {
        $this->assertSame($encoded, (new ImageMetaEncoder())->encode($input, 500));
    }

    /**
     * @dataProvider provideValues
     */
    #[DataProvider('provideValues')]
    public function testDecodesTheStoredValue(string $input, string $encoded, string $decoded): void
    {
        $this->assertSame($decoded, (new ImageMetaEncoder())->decode($encoded));
    }

    /**
     * @return iterable<string, array{string, string, string}> Input, stored value, decoded value
     */
    public static function provideValues(): iterable
    {
        yield 'plain text' => ['Gipfelgrat am Pilatus', 'Gipfelgrat am Pilatus', 'Gipfelgrat am Pilatus'];

        yield 'umlauts and ampersand are not touched' => ['Znüni & Zvieri', 'Znüni & Zvieri', 'Znüni & Zvieri'];

        yield 'less-than sign does not truncate the text' => ['Höhe < 3000 m', 'Höhe &#60; 3000 m', 'Höhe < 3000 m'];

        yield 'apostrophe' => ["Foto: O'Brien", 'Foto: O&#39;Brien', "Foto: O'Brien"];

        yield 'quotes and brackets' => ['Die "Schlüsselstelle" (T4)', 'Die &#34;Schlüsselstelle&#34; &#40;T4&#41;', 'Die "Schlüsselstelle" (T4)'];

        yield 'html is encoded, not executed' => [
            '<script>alert(1)</script>',
            '&#60;script&#62;alert&#40;1&#41;&#60;/script&#62;',
            '<script>alert(1)</script>',
        ];

        yield 'insert tags are removed' => ['Hallo {{env::host}} Welt', 'Hallo  Welt', 'Hallo  Welt'];

        yield 'nested insert tags are removed' => ['Hallo {{a::{{b}}}}', 'Hallo', 'Hallo'];

        yield 'incomplete insert tags are encoded' => ['Hallo {{env::host', 'Hallo &#123;&#123;env::host', 'Hallo {{env::host'];

        yield 'surrounding whitespace is removed' => ['  Abstieg  ', 'Abstieg', 'Abstieg'];
    }

    public function testLimitsTheLengthOfTheEnteredText(): void
    {
        $encoder = new ImageMetaEncoder();

        // The limit applies to the text the member has entered
        $this->assertSame('ab&#60;', $encoder->encode('ab<cd', 3));
        $this->assertSame('äöü', $encoder->encode('äöüäöü', 3));
    }

    public function testDoesNotEncodeTwice(): void
    {
        $encoder = new ImageMetaEncoder();

        $stored = $encoder->encode("Höhe < 3000 m, Foto: O'Brien", 500);

        // Reading the value into the form and saving it again must not change it
        $this->assertSame($stored, $encoder->encode($encoder->decode($stored), 500));
    }

    public function testReturnsValuesStoredBeforeTheEncodingUnchanged(): void
    {
        $this->assertSame('Abstieg über den Grat', (new ImageMetaEncoder())->decode('Abstieg über den Grat'));
    }

    public function testIgnoresNonScalarValues(): void
    {
        $encoder = new ImageMetaEncoder();

        $this->assertSame('', $encoder->encode(null, 500));
        $this->assertSame('', $encoder->encode(['a'], 500));
        $this->assertSame('', $encoder->decode(null));
    }
}
