<?php

declare(strict_types=1);

namespace Odtphp\Tests;

use Odtphp\Odf;
use Odtphp\Exceptions\OdfException;
use Odtphp\Exceptions\SegmentException;
use Odtphp\Zip\PhpZipProxy;

require_once 'OdtTestCase.php';

/**
 * Regression tests for the issues found in the code review.
 */
class ReviewRegressionTest extends OdtTestCase {

  private const IMAGE = __DIR__ . '/files/images/test.jpg';

  /**
   * Files to delete after each test.
   *
   * @var string[]
   */
  private array $cleanup = [];

  protected function tearDown(): void {
    foreach ($this->cleanup as $path) {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  private function tmpPath(string $suffix = ''): string {
    $path = tempnam(sys_get_temp_dir(), 'odtphp_test_') . $suffix;
    $this->cleanup[] = $path;
    return $path;
  }

  private function zipEntry(string $odt, string $entry): string {
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($odt));
    $data = $zip->getFromName($entry);
    $zip->close();
    $this->assertIsString($data);
    return $data;
  }

  public function testPhpZipProxyAddFileWithoutLocalName(): void {
    $zipPath = $this->tmpPath('.zip');
    $proxy = new PhpZipProxy();
    $this->assertTrue($proxy->open($zipPath));
    $this->assertTrue($proxy->addFile(self::IMAGE));
    $this->assertTrue($proxy->close());
  }

  public function testSegmentSetImageAcceptsNumericStrings(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->setImage('department_name', self::IMAGE, -1, '3.5', '2');
    $segment->merge();
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $content = $this->zipEntry($out, 'content.xml');
    $this->assertStringContainsString('svg:width="3.5cm" svg:height="2cm"', $content);
  }

  public function testCorruptImageThrowsOdfExceptionWithStrictErrorHandler(): void {
    $empty = $this->tmpPath('.png');
    file_put_contents($empty, '');
    // Like Symfony and Laravel: skip errors that @ suppressed.
    set_error_handler(static function (int $no, string $msg): bool {
      if (!(error_reporting() & $no)) {
        return FALSE;
      }
      throw new \ErrorException($msg, 0, $no);
    });
    try {
      $odf = new Odf(__DIR__ . '/files/input/ImageTest.odt', $this->odfPhpZipConfig());
      $this->expectException(OdfException::class);
      $odf->setImage('test_image', $empty);
    }
    finally {
      restore_error_handler();
    }
  }

  public function testSetVarsConvertsCharsetBeforeEscaping(): void {
    $odf = new Odf(__DIR__ . '/files/input/EncodingTest.odt', $this->odfPhpZipConfig());
    $odf->setVars('special_chars', "caf\xE9 & co", TRUE, 'ISO-8859-1');
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $this->assertStringContainsString('café &amp; co', $this->zipEntry($out, 'content.xml'));
  }

  public function testSegmentSetVarsConvertsCharsetBeforeEscaping(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->setVars('department_name', "caf\xE9 & co", TRUE, 'ISO-8859-1');
    $segment->merge();
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $this->assertStringContainsString('café &amp; co', $this->zipEntry($out, 'content.xml'));
  }

  public function testSegmentMergePcreFailureThrows(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    try {
      $this->expectException(SegmentException::class);
      $segment->merge();
    }
    finally {
      ini_set('pcre.jit', $jit);
      ini_set('pcre.backtrack_limit', $limit);
    }
  }

  public function testMergeSegmentPcreFailureThrows(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->merge();
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    try {
      $this->expectException(OdfException::class);
      $odf->mergeSegment($segment);
    }
    finally {
      ini_set('pcre.jit', $jit);
      ini_set('pcre.backtrack_limit', $limit);
    }
  }

  public function testExtensionlessImageDoesNotLeakPclZipTmpDir(): void {
    $image = $this->tmpPath();
    copy(self::IMAGE, $image);
    $odf = new Odf(__DIR__ . '/files/input/ImageTest.odt', $this->odfPclZipConfig());
    $odf->setImage('test_image', $image);
    $pattern = sys_get_temp_dir() . '/tmpdir_odtphp_*';
    $before = count(glob($pattern) ?: []);
    try {
      $odf->saveToDisk($this->tmpPath('.odt'));
      $this->fail('Expected OdfException for an image without extension');
    }
    catch (OdfException $e) {
      $this->assertStringContainsString('no file extension', $e->getMessage());
    }
    $this->assertCount($before, glob($pattern) ?: []);
  }

  public function testMergeSegmentTwiceDoesNotDuplicateManifestEntries(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->setImage('department_name', self::IMAGE);
    $segment->merge();
    $odf->mergeSegment($segment);
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $manifest = $this->zipEntry($out, 'META-INF/manifest.xml');
    $this->assertSame(1, substr_count($manifest, 'manifest:full-path="Pictures/test.jpg"'));
  }

  public function testMissingImageAtSaveThrows(): void {
    $image = $this->tmpPath('.jpg');
    copy(self::IMAGE, $image);
    $odf = new Odf(__DIR__ . '/files/input/ImageTest.odt', $this->odfPhpZipConfig());
    $odf->setImage('test_image', $image);
    unlink($image);
    $this->expectException(OdfException::class);
    $odf->saveToDisk($this->tmpPath('.odt'));
  }

  public function testSegmentIsIterable(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $names = [];
    foreach ($odf->setSegment('departments') as $child) {
      $names[] = $child->getName();
    }
    $this->assertSame(['employees'], $names);
  }

}
