<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use Odtphp\Odf;

require_once 'OdtTestCase.php';

/**
 * Tests for the row.* segments, which repeat a table row.
 */
class RowSegmentTest extends OdtTestCase {

  private string $template = '';

  protected function tearDown(): void {
    if ($this->template !== '' && file_exists($this->template)) {
      unlink($this->template);
    }
  }

  private function open(string $body): Odf {
    $this->template = tempnam(sys_get_temp_dir(), 'odtphp_test_');
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($this->template, \ZipArchive::OVERWRITE));
    $zip->addFromString('content.xml', '<doc xmlns:table="urn:table" xmlns:text="urn:text">' . $body . '</doc>');
    $zip->addFromString('styles.xml', '<styles/>');
    $zip->addFromString('META-INF/manifest.xml', '<manifest/>');
    $zip->close();
    return new Odf($this->template);
  }

  private function row(string $text): string {
    return '<table:table-row table:style-name="r"><text:p>' . $text . '</text:p></table:table-row>';
  }

  private function content(Odf $odf): string {
    $xml = (string) $odf;
    $this->assertNotFalse(simplexml_load_string($xml), 'The XML is not well-formed');
    return strip_tags(str_replace('</text:p>', '|', $xml));
  }

  public function testRowsBeforeTheSegmentRowAreNotRepeated(): void {
    $odf = $this->open(
      '<table:table>' . $this->row('Header')
      . $this->row('[!-- BEGIN row.item --]{name}[!-- END row.item --]')
      . $this->row('Total') . '</table:table>'
    );

    $item = $odf->setSegment('item');
    foreach (['one', 'two'] as $name) {
      $item->setVars('name', $name);
      $item->merge();
    }
    $odf->mergeSegment($item);

    $this->assertSame('Header|one|two|Total|', $this->content($odf));
  }

  public function testRowSegmentStaysInsideItsParentSegment(): void {
    $odf = $this->open(
      '<table:table>' . $this->row('Summary') . '</table:table>'
      . '<text:p>[!-- BEGIN order --]</text:p>'
      . '<table:table>' . $this->row('Order {number}')
      . $this->row('[!-- BEGIN row.item --]{name}[!-- END row.item --]') . '</table:table>'
      . '<text:p>[!-- END order --]</text:p>'
    );

    $order = $odf->setSegment('order');
    foreach (['1' => ['a', 'b'], '2' => ['c']] as $number => $names) {
      foreach ($names as $name) {
        $order->item->setVars('name', $name);
        $order->item->merge();
      }
      $order->setVars('number', (string) $number);
      $order->merge();
    }
    $odf->mergeSegment($order);

    $this->assertSame('Summary||Order 1|a|b||Order 2|c||', $this->content($odf));
  }

  public function testEachTableKeepsItsOwnRowSegment(): void {
    $odf = $this->open(
      '<table:table>' . $this->row('First') . $this->row('[!-- BEGIN row.a --]{x}[!-- END row.a --]') . '</table:table>'
      . '<table:table>' . $this->row('Second') . $this->row('[!-- BEGIN row.b --]{y}[!-- END row.b --]') . '</table:table>'
    );

    foreach (['a' => 'x', 'b' => 'y'] as $name => $variable) {
      $segment = $odf->setSegment($name);
      foreach (['1', '2'] as $value) {
        $segment->setVars($variable, $name . $value);
        $segment->merge();
      }
      $odf->mergeSegment($segment);
    }

    $this->assertSame('First|a1|a2|Second|b1|b2|', $this->content($odf));
  }

  public function testLargeRowsBeforeTheSegmentRow(): void {
    $large = str_repeat('<text:span>text</text:span> [!-- ', 50000);
    $odf = $this->open(
      '<table:table>' . $this->row($large)
      . $this->row($large . '[!-- BEGIN row.item --]{name}[!-- END row.item --]') . '</table:table>'
    );

    $this->assertStringStartsWith('<table:table-row', $odf->setSegment('item')->getXml());
    $this->assertSame(1, substr_count($odf->setSegment('item')->getXml(), '<table:table-row'));
  }

  public function testNestedTableBeforeTheMarkerInTheSameRow(): void {
    $odf = $this->open(
      '<table:table>' . $this->row('Header') . '<table:table-row><table:table>' . $this->row('n') . '<table:table-row/></table:table>'
      . '<text:p>[!-- BEGIN row.item --]{name}[!-- END row.item --]</text:p></table:table-row></table:table>'
    );

    $item = $odf->setSegment('item');
    foreach (['one', 'two'] as $name) {
      $item->setVars('name', $name);
      $item->merge();
    }
    $odf->mergeSegment($item);

    $this->assertSame('Header|n|one|n|two|', $this->content($odf));
  }

  public function testOtherMarkerBeforeTheSegmentInTheSameRow(): void {
    $odf = $this->open(
      '<table:table><table:table-row><text:p>[!-- BEGIN row --]x[!-- END row --]</text:p>'
      . '<text:p>[!-- BEGIN row.item --]{name}[!-- END row.item --]</text:p></table:table-row></table:table>'
    );

    $this->assertStringStartsWith('<table:table-row', $odf->setSegment('item')->getXml());
  }

  public function testEmptyRowDoesNotStartASegment(): void {
    $odf = $this->open(
      '<table:table><table:table-row/>' . $this->row('Header') . '</table:table>'
      . '<text:p>[!-- BEGIN row.item --]{name}[!-- END row.item --]</text:p><table:table>' . $this->row('Total') . '</table:table>'
    );

    $this->assertSame('{name}', $odf->setSegment('row.item')->getXml());
  }

}
