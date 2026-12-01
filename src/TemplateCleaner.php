<?php

declare(strict_types=1);

namespace Odtphp;

/**
 * Repairs the tags that an office suite split with formatting markup.
 *
 * LibreOffice often stores "{name}" as "{na<text:span ...>me</text:span>}"
 * (spell checking, autocorrection, editing session ids...), and odtphp could
 * not find the tag any more. The markup found inside a variable or a segment
 * marker is moved right after it: the visible text doesn't change, and the XML
 * stays well-formed because the tags keep their order.
 */
final class TemplateCleaner {

  /**
   * Markup that may be found inside a tag.
   */
  private const INLINE_TAG = '(?:<text:span\b[^>]*>|</text:span>|<text:bookmark(?:-start|-end)?\b[^>]*/>|<text:soft-page-break/>)';

  /**
   * Longest tag (delimiters included) that is repaired.
   */
  private const MAX_LENGTH = 200;

  /**
   * Repairs the variables and the segment markers of an XML document.
   *
   * @param string $xml
   *   The content of content.xml or styles.xml.
   * @param string $left
   *   Left delimiter of the variables.
   * @param string $right
   *   Right delimiter of the variables.
   *
   * @return string
   *   The repaired XML.
   */
  public static function clean(string $xml, string $left, string $right): string {
    if (!preg_match('#<text:span\b|<text:bookmark|<text:soft-page-break#', $xml)) {
      return $xml;
    }
    $tag = self::INLINE_TAG;

    $marker = '#' . self::literal('[!-- ') . $tag . '*(?:' . self::literal('BEGIN') . '|' . self::literal('END') . ')'
      . $tag . '*' . self::literal(' ') . '(?:[^\s<>\[\]]|' . $tag . ')+?' . self::literal(' --]') . '#';
    $xml = preg_replace_callback($marker, self::moveMarkup(...), $xml) ?? $xml;

    $excluded = preg_quote($left . $right, '#');
    $variable = '#' . self::literal($left) . '(?:[^\s<>' . $excluded . ']|' . $tag . ')+?' . self::literal($right) . '#';
    return preg_replace_callback($variable, self::moveMarkup(...), $xml) ?? $xml;
  }

  /**
   * Moves the markup of a tag after its text.
   *
   * @param array<int, string> $match
   *   The tag found by clean().
   *
   * @return string
   *   The tag, followed by its markup.
   */
  private static function moveMarkup(array $match): string {
    if (!str_contains($match[0], '<')) {
      return $match[0];
    }
    $text = (string) preg_replace('#<[^>]*>#', '', $match[0]);
    if (strlen($text) > self::MAX_LENGTH) {
      return $match[0];
    }
    preg_match_all('#<[^>]*>#', $match[0], $tags);
    return $text . implode('', $tags[0]);
  }

  /**
   * Regular expression matching a text, with inline markup between its characters.
   *
   * @param string $text
   *   The text to match.
   *
   * @return string
   *   The regular expression (without delimiters).
   */
  private static function literal(string $text): string {
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === FALSE) {
      $chars = str_split($text);
    }
    return implode(self::INLINE_TAG . '*', array_map(static fn(string $char): string => preg_quote($char, '#'), $chars));
  }

}
