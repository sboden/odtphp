<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use Odtphp\TemplateCleaner;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the repair of tags split by an office suite.
 *
 * Ported from james2001/odtphp.
 */
class TemplateCleanerTest extends TestCase {

  /**
   * @return array<string, array{string, string}>
   */
  public static function provider(): array {
    $bold = '<text:span text:style-name="T1">';

    return [
      'variable' => [
        '<text:p>{na' . $bold . 'me</text:span>}</text:p>',
        '<text:p>{name}' . $bold . '</text:span></text:p>',
      ],
      'variable across two spans' => [
        '<text:p>' . $bold . 'x {na</text:span>' . $bold . 'me} y</text:span></text:p>',
        '<text:p>' . $bold . 'x {name}</text:span>' . $bold . ' y</text:span></text:p>',
      ],
      'delimiter split' => [
        '<text:p>{' . $bold . 'name</text:span>}</text:p>',
        '<text:p>{name}' . $bold . '</text:span></text:p>',
      ],
      'bookmark' => [
        '<text:p>{na<text:bookmark text:name="b"/>me}</text:p>',
        '<text:p>{name}<text:bookmark text:name="b"/></text:p>',
      ],
      'segment marker' => [
        '<text:p>[!-- ' . $bold . 'BEGIN</text:span> ro' . $bold . 'ws</text:span> --]</text:p>',
        '<text:p>[!-- BEGIN rows --]' . $bold . '</text:span>' . $bold . '</text:span></text:p>',
      ],
      'end marker' => [
        '<text:p>[!-- E' . $bold . 'ND rows --</text:span>]</text:p>',
        '<text:p>[!-- END rows --]' . $bold . '</text:span></text:p>',
      ],
      'tags already whole' => [
        '<text:p>' . $bold . '{name}</text:span> [!-- BEGIN rows --]</text:p>',
        '<text:p>' . $bold . '{name}</text:span> [!-- BEGIN rows --]</text:p>',
      ],
      'braces around text with spaces' => [
        '<text:p>{not ' . $bold . 'a</text:span> tag}</text:p>',
        '<text:p>{not ' . $bold . 'a</text:span> tag}</text:p>',
      ],
      'paragraph boundary' => [
        '<text:p>{na</text:p><text:p>me}</text:p>',
        '<text:p>{na</text:p><text:p>me}</text:p>',
      ],
      'no inline markup' => [
        '<text:p>{name}</text:p>',
        '<text:p>{name}</text:p>',
      ],
    ];
  }

  /**
   * @dataProvider provider
   */
  public function testClean(string $xml, string $expected): void {
    $this->assertSame($expected, TemplateCleaner::clean($xml, '{', '}'));
  }

  public function testCustomDelimiters(): void {
    $xml = '<text:p>[[na<text:span text:style-name="T1">me]</text:span>]</text:p>';

    $this->assertSame(
      '<text:p>[[name]]<text:span text:style-name="T1"></text:span></text:p>',
      TemplateCleaner::clean($xml, '[[', ']]')
    );
  }

  public function testTooLongTagIsNotChanged(): void {
    $xml = '<text:p>{' . str_repeat('a', 200) . '<text:span>b</text:span>}</text:p>';

    $this->assertSame($xml, TemplateCleaner::clean($xml, '{', '}'));
  }

}
