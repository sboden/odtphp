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
      if (is_dir($path)) {
        rmdir($path);
      }
      elseif (file_exists($path)) {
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

  public function testExtensionlessImageIsSavedWithItsMimeType(): void {
    $image = $this->tmpPath();
    copy(self::IMAGE, $image);
    $odf = new Odf(__DIR__ . '/files/input/ImageTest.odt', $this->odfPclZipConfig());
    $odf->setImage('test_image', $image);
    $pattern = sys_get_temp_dir() . '/tmpdir_odtphp_*';
    $before = count(glob($pattern) ?: []);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    // The MIME type comes from the file content, not from the file name.
    $this->assertStringContainsString('manifest:media-type="image/jpeg" manifest:full-path="Pictures/' . basename($image) . '"', $this->zipEntry($out, 'META-INF/manifest.xml'));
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

  /**
   * @return array<string, array{string}>
   */
  public static function requiredEntryProvider(): array {
    return [
      'content.xml' => ['content.xml'],
      'manifest.xml' => ['META-INF/manifest.xml'],
      'styles.xml' => ['styles.xml'],
    ];
  }

  /**
   * @dataProvider requiredEntryProvider
   */
  public function testMissingRequiredEntryThrowsOdfException(string $entry): void {
    $template = $this->tmpPath('.odt');
    copy(__DIR__ . '/files/input/ImageTest.odt', $template);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($template));
    $this->assertTrue($zip->deleteName($entry));
    $zip->close();

    $this->expectException(OdfException::class);
    $this->expectExceptionMessage('Error during ' . basename($entry) . ' extraction');
    new Odf($template, $this->odfPhpZipConfig());
  }

  public function testSegmentIsIterable(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $names = [];
    foreach ($odf->setSegment('departments') as $child) {
      $names[] = $child->getName();
    }
    $this->assertSame(['employees'], $names);
  }

  /**
   * Copy the test image to a file whose name holds XML special characters.
   */
  private function imageWithXmlSpecialName(): string {
    $dir = $this->tmpPath('_dir');
    mkdir($dir);
    $image = $dir . '/x" q="<&.jpg';
    copy(self::IMAGE, $image);
    // Files first: tearDown() removes paths in order.
    array_unshift($this->cleanup, $image);
    return $image;
  }

  /**
   * Assert that the image file name is escaped in content.xml and manifest.xml.
   */
  private function assertImageNameEscaped(string $out): void {
    $name = 'x" q="<&.jpg';
    $dom = new \DOMDocument();
    $this->assertTrue(@$dom->loadXML($this->zipEntry($out, 'content.xml')), 'content.xml is not well-formed');
    $images = $dom->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:drawing:1.0', 'image');
    $this->assertSame(1, $images->length);
    $this->assertSame('Pictures/' . $name, $images->item(0)->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));

    $this->assertTrue(@$dom->loadXML($this->zipEntry($out, 'META-INF/manifest.xml')), 'manifest.xml is not well-formed');
    $paths = [];
    foreach ($dom->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:manifest:1.0', 'file-entry') as $entry) {
      $paths[] = $entry->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:manifest:1.0', 'full-path');
    }
    $this->assertContains('Pictures/' . $name, $paths);

    // The ZIP entry keeps the raw name, so the escaped href resolves to it.
    $this->zipEntry($out, 'Pictures/' . $name);
  }

  /**
   * @return array<string, array{string}>
   */
  public static function imageSetterProvider(): array {
    return [
      'setImage' => ['setImage'],
      'setImageMm' => ['setImageMm'],
      'setImagePixel' => ['setImagePixel'],
    ];
  }

  /**
   * @dataProvider imageSetterProvider
   */
  public function testImageFileNameIsXmlEscaped(string $method): void {
    $odf = new Odf(__DIR__ . '/files/input/ImageTest.odt', $this->odfPhpZipConfig());
    $odf->$method('test_image', $this->imageWithXmlSpecialName());
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $this->assertImageNameEscaped($out);
  }

  public function testSegmentImageFileNameIsXmlEscaped(): void {
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->setImage('department_name', $this->imageWithXmlSpecialName());
    $segment->merge();
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $this->assertImageNameEscaped($out);
  }

  public function testMergeSegmentKeepsBackreferenceSyntaxLiteral(): void {
    // Each of these is special in a preg_replace() replacement string.
    $value = 'cost $0 ${1} \\1 \\\\ end';
    $odf = new Odf(__DIR__ . '/files/input/NestedSegmentTest.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('departments');
    $segment->setVars('department_name', $value);
    $segment->merge();
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);
    $content = $this->zipEntry($out, 'content.xml');
    $this->assertStringContainsString($value, $content);
    $this->assertStringNotContainsString('BEGIN departments', $content);
  }

  public function testTableRowSegmentDoesNotRepeatTheHeaderRow(): void {
    // The table has a header row, then the row with the segment.
    $odf = new Odf(__DIR__ . '/../../examples/tutorial6.odt', $this->odfPhpZipConfig());
    $segment = $odf->setSegment('articles');
    for ($i = 1; $i <= 3; $i++) {
      $segment->setVars('titreArticle', "Title $i");
      $segment->setVars('texteArticle', "Text $i");
      $segment->merge();
    }
    $odf->mergeSegment($segment);
    $out = $this->tmpPath('.odt');
    $odf->saveToDisk($out);

    $dom = new \DOMDocument();
    $this->assertTrue($dom->loadXML($this->zipEntry($out, 'content.xml')));
    $rows = [];
    foreach ($dom->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:table:1.0', 'table-row') as $row) {
      $rows[] = $row->textContent;
    }
    $this->assertSame(['TitreArticle', 'Title 1Text 1', 'Title 2Text 2', 'Title 3Text 3'], $rows);
  }

  /**
   * With strict detection, mb_convert_encoding() returns FALSE when no charset
   * of the list matches. The value must not disappear without an error.
   *
   * @dataProvider unconvertibleValueProvider
   */
  public function testUnconvertibleValueThrows(string $exception, callable $setValue): void {
    $previous = (string) ini_get('mbstring.strict_detection');
    ini_set('mbstring.strict_detection', '1');
    try {
      $this->expectException($exception);
      // The @ hides the PHP warning about the failed detection.
      @$setValue("\xFF\x80", 'ASCII,UTF-8');
    }
    finally {
      ini_set('mbstring.strict_detection', $previous);
    }
  }

  /**
   * @return array<string, array{class-string<\Throwable>, callable}>
   */
  public static function unconvertibleValueProvider(): array {
    $template = __DIR__ . '/files/fixtures/segment-images.odt';
    return [
      'Odf::setVars' => [
        OdfException::class,
        static fn(string $value, string $charset) => (new Odf(__DIR__ . '/files/input/BasicTest1.odt'))->setVars('titre', $value, TRUE, $charset),
      ],
      'Segment::setVars' => [
        SegmentException::class,
        static fn(string $value, string $charset) => (new Odf($template))->setSegment('rows')->setVars('name', $value, TRUE, $charset),
      ],
      'Odf::updateCustomProperty' => [
        OdfException::class,
        static fn(string $value, string $charset) => (new Odf(__DIR__ . '/files/input/CustomPropertiesTest.odt'))->updateCustomProperty('Name', $value, TRUE, $charset),
      ],
    ];
  }

}
