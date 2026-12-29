<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use Odtphp\Odf;
use Odtphp\Zip\PclZipProxy;
use Odtphp\Zip\PhpZipProxy;

require_once 'OdtTestCase.php';

/**
 * Checks the ZIP structure of the saved documents.
 *
 * LibreOffice writes some entries with a data descriptor (bit 3 of the general
 * purpose flag). PclZip kept that bit when it rewrote the archive, but did not
 * write the descriptor: the saved document was not a valid ZIP file.
 *
 * Fix and libreoffice25.odt fixture ported from atos-df-rennes/odtphp.
 */
class ZipIntegrityTest extends OdtTestCase {

  private const TEMPLATE = __DIR__ . '/files/fixtures/libreoffice25.odt';

  private const IMAGE = __DIR__ . '/files/fixtures/images/red.png';

  /**
   * @return array<string, array{class-string}>
   */
  public static function zipProxyProvider(): array {
    return [
      'ZipArchive' => [PhpZipProxy::class],
      'PclZip' => [PclZipProxy::class],
    ];
  }

  /**
   * Without data descriptors in the template, the test below proves nothing.
   */
  public function testTemplateHasDataDescriptors(): void {
    $entries = $this->dataDescriptorEntries((string) file_get_contents(self::TEMPLATE));
    $this->assertNotEmpty($entries);
    $this->assertNotContains(FALSE, $entries);
  }

  /**
   * @dataProvider zipProxyProvider
   */
  public function testSavedArchiveIsValid(string $zipProxy): void {
    $out = (string) tempnam(sys_get_temp_dir(), 'odtphp_test_');
    try {
      $odf = new Odf(self::TEMPLATE, ['ZIP_PROXY' => $zipProxy]);
      $odf->setVars('BI', 'Test');
      $odf->setImage('PI', self::IMAGE);
      $odf->saveToDisk($out);
      $bytes = (string) file_get_contents($out);
    }
    finally {
      unlink($out);
    }

    $invalid = array_keys($this->dataDescriptorEntries($bytes), FALSE, TRUE);
    $this->assertSame([], $invalid, 'Entries that announce a data descriptor but have none');
  }

  /**
   * Find the entries that announce a data descriptor.
   *
   * ZipArchive accepts the invalid archives, so the headers are read directly.
   *
   * @param string $bytes
   *   The content of the ZIP file.
   *
   * @return array<string, bool>
   *   Whether the descriptor is really there, keyed by entry name.
   */
  private function dataDescriptorEntries(string $bytes): array {
    $end = strrpos($bytes, "PK\x05\x06");
    $this->assertNotFalse($end, 'No end of central directory');
    ['count' => $count, 'offset' => $offset] = unpack('vcount/Vsize/Voffset', $bytes, $end + 10);
    $this->assertGreaterThan(0, $count);

    $entries = [];
    for ($i = 0; $i < $count; $i++) {
      $this->assertSame("PK\x01\x02", substr($bytes, $offset, 4));
      $central = unpack('vflag/vmethod/Vtime/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Vlocal', $bytes, $offset + 8);
      $name = substr($bytes, $offset + 46, $central['name']);
      $this->assertSame("PK\x03\x04", substr($bytes, $central['local'], 4));
      $local = unpack('vflag/vmethod/Vtime/Vcrc/Vcompressed/Vsize/vname/vextra', $bytes, $central['local'] + 6);
      if ((($central['flag'] | $local['flag']) & 8) !== 0) {
        $dataEnd = $central['local'] + 30 + $local['name'] + $local['extra'] + $central['compressed'];
        $entries[$name] = substr($bytes, $dataEnd, 4) === "PK\x07\x08";
      }
      $offset += 46 + $central['name'] + $central['extra'] + $central['comment'];
    }
    return $entries;
  }

}
