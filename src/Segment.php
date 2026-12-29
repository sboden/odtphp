<?php

declare(strict_types=1);

namespace Odtphp;

use Odtphp\Odf;
use Odtphp\SegmentIterator;
use Odtphp\Exceptions\SegmentException;

/**
 * Class for handling templating segments with ODT files.
 *
 * Requires PHP 8.1+ and either the Zip extension or the PclZip library.
 *
 * @copyright GPL License 2008 - Julien Pauli - Cyril PIERRE de GEYER - Anaska (http://www.anaska.com)
 * @license http://www.gnu.org/copyleft/gpl.html GPL License
 *
 * @implements \IteratorAggregate<int, Segment>
 */
class Segment implements \IteratorAggregate, \Countable {
  /**
   * XML content of the segment.
   */
  protected string $xml;

  /**
   * Parsed XML content of the segment.
   */
  protected string $xmlParsed = '';

  /**
   * Name of the segment.
   */
  protected string $name;

  /**
   * Child segments of this segment.
   *
   * @var array<string, Segment>
   */
  protected array $children = [];

  /**
   * Variables to be replaced in the segment.
   *
   * @var array<string, string>
   */
  protected array $vars = [];

  /**
   * Manifest variables for the segment.
   *
   * @var array<int, string>
   */
  protected array $manifestVars = [];

  /**
   * Images used in the segment.
   *
   * @var array<string, string>
   */
  protected array $images = [];

  /**
   * ODT file object.
   *
   * @var \Odtphp\Odf
   */
  protected Odf $odf;

  /**
   * Constructor.
   *
   * @param string $name
   *   Name of the segment to construct.
   * @param string $xml
   *   XML tree of the segment.
   * @param \Odtphp\Odf $odf
   *   ODT file object.
   */
  public function __construct(string $name, string $xml, Odf $odf) {
    $this->name = $name;
    $this->xml = $xml;
    $this->odf = $odf;
    $this->analyseChildren($this->xml);
  }

  /**
   * Returns the name of the segment.
   *
   * @return string
   *   The name of the segment.
   */
  public function getName(): string {
    return $this->name;
  }

  /**
   * Checks if the segment has children.
   *
   * @return bool
   *   TRUE if the segment has children, FALSE otherwise.
   */
  public function hasChildren(): bool {
    return !empty($this->children);
  }

  /**
   * Implements the Countable interface.
   *
   * @return int
   *   Number of children in the segment.
   */
  public function count(): int {
    return count($this->children);
  }

  /**
   * Implements the IteratorAggregate interface.
   *
   * @return \RecursiveIteratorIterator<SegmentIterator>
   *   Iterator for the segment's children.
   */
  public function getIterator(): \RecursiveIteratorIterator {
    return new \RecursiveIteratorIterator(new SegmentIterator($this->children), 1);
  }

  /**
   * Replace variables of the template in the XML code.
   *
   * All the children are also processed.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   When the regular expression fails.
   *
   * @return string
   *   The merged XML content with variables replaced.
   */
  public function merge(): string {
    $this->xmlParsed .= str_replace(array_keys($this->vars), array_values($this->vars), $this->xml);
    if ($this->hasChildren()) {
      foreach ($this->children as $child) {
        $this->xmlParsed = str_replace($child->xml, ($child->xmlParsed === "") ? $child->merge() : $child->xmlParsed, $this->xmlParsed);
        $child->xmlParsed = '';
        // Bubble child images and manifest entries up to this segment so the
        // parent Odf can batch-add them all in saveInternal().
        $this->images += $child->images;
        $child->images = [];
        foreach ($child->manifestVars as $file) {
          $this->manifestVars[] = $file;
        }
        $child->manifestVars = [];
      }
    }
    $safeName = preg_quote($this->name, '/');
    $reg = "/\[!--\sBEGIN\s$safeName\s--\](.*)\[!--\sEND\s$safeName\s--\]/smU";
    $parsed = preg_replace($reg, '$1', $this->xmlParsed);
    if ($parsed === NULL) {
      throw new SegmentException("{$this->name} cannot be merged: " . preg_last_error_msg());
    }
    $this->xmlParsed = $parsed;
    return $this->xmlParsed;
  }

  /**
   * Analyse the XML code to find children segments.
   *
   * @param string $xml
   *   XML content to analyse.
   *
   * @return $this
   *   The current segment instance.
   */
  protected function analyseChildren(string $xml): self {
    $reg2 = "#\[!--\sBEGIN\s([\S]*)\s--\](.*)\[!--\sEND\s(\\1)\s--\]#smU";
    preg_match_all($reg2, $xml, $matches);
    for ($i = 0, $size = count($matches[0]); $i < $size; $i++) {
      if ($matches[1][$i] != $this->name) {
        $this->children[$matches[1][$i]] = new self($matches[1][$i], $matches[0][$i], $this->odf);
      }
      else {
        $this->analyseChildren($matches[2][$i]);
      }
    }
    return $this;
  }

  /**
   * Assign a template variable to replace.
   *
   * @param string $key
   *   The variable key to replace.
   * @param string $value
   *   The value to replace the variable with.
   * @param bool $encode
   *   Whether to HTML encode the value.
   * @param string $charset
   *   Character set for encoding.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   If the variable is not found in the segment.
   *
   * @return $this
   *   The current segment instance.
   */
  public function setVars(string $key, string|null $value, bool $encode = TRUE, string $charset = 'UTF-8'): self {
    $this->assertVariableExists($key);
    // Convert to UTF-8 first: htmlspecialchars() below expects UTF-8 input.
    $value = ($charset != 'UTF-8') ? mb_convert_encoding($value ?? '', 'UTF-8', $charset) : $value;
    if ($value === FALSE) {
      throw new SegmentException("Could not convert the value of $key from $charset to UTF-8");
    }
    $value = $encode ? htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8') : ($value ?? '');
    $this->vars[$this->odf->getConfig('DELIMITER_LEFT') . $key . $this->odf->getConfig('DELIMITER_RIGHT')] = str_replace("\n", "<text:line-break/>", $value);
    return $this;
  }

  /**
   * Throw an exception when a variable is not in the segment.
   *
   * @param string $key
   *   Name of the variable.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   When the variable is not found.
   */
  private function assertVariableExists(string $key): void {
    if (!str_contains($this->xml, $this->odf->getConfig('DELIMITER_LEFT') . $key . $this->odf->getConfig('DELIMITER_RIGHT'))) {
      throw new SegmentException("var $key not found in {$this->getName()}");
    }
  }

  /**
   * Assign a template variable as a picture.
   *
   * @param string $key
   *   Name of the variable within the template.
   * @param string $value
   *   Path to the picture.
   * @param int $page
   *   Anchor to page number (or -1 if anchor-type is as-char).
   * @param int|float|string|null $width
   *   Width of picture in cm. When only the height is given, the width keeps
   *   the aspect ratio. When both are empty, the original size is used.
   * @param int|float|string|null $height
   *   Height of picture in cm. When only the width is given, the height keeps
   *   the aspect ratio. When both are empty, the original size is used.
   * @param int|float|string|null $offsetX
   *   Horizontal offset in cm (ignored if $page is -1, 0 if null).
   * @param int|float|string|null $offsetY
   *   Vertical offset in cm (ignored if $page is -1, 0 if null).
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   If the variable is not found in the segment.
   * @throws \Odtphp\Exceptions\OdfException
   *   If the image is invalid.
   *
   * @return $this
   *   The current segment instance.
   */
  public function setImage(string $key, string $value, int $page = -1, int|float|string|null $width = NULL, int|float|string|null $height = NULL, int|float|string|null $offsetX = NULL, int|float|string|null $offsetY = NULL): self {
    // Numeric strings were the documented type before; cast them to numbers.
    $width = $width === NULL ? NULL : (float) $width;
    $height = $height === NULL ? NULL : (float) $height;
    $offsetX = $offsetX === NULL ? NULL : (float) $offsetX;
    $offsetY = $offsetY === NULL ? NULL : (float) $offsetY;
    $this->assertVariableExists($key);
    [$file, $size] = $this->odf->registerImage($value);
    $filename = pathinfo($file, PATHINFO_FILENAME);
    $filenameSafe = htmlspecialchars($filename, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $fileSafe = htmlspecialchars($file, ENT_QUOTES | ENT_XML1, 'UTF-8');
    if (!$width && !$height) {
      [$width, $height] = $size;
      $width *= $this->odf->getPixelToCm();
      $height *= $this->odf->getPixelToCm();
    }
    elseif (!$height) {
      $height = $width * $size[1] / $size[0];
    }
    elseif (!$width) {
      $width = $height * $size[0] / $size[1];
    }
    $offsetX ??= 0;
    $offsetY ??= 0;
    $anchor = $page === -1 ? 'text:anchor-type="as-char"' : "text:anchor-type=\"page\" text:anchor-page-number=\"{$page}\" svg:x=\"{$offsetX}cm\" svg:y=\"{$offsetY}cm\"";
    $xml = <<<IMG
<draw:frame draw:style-name="fr1" draw:name="$filenameSafe" {$anchor} svg:width="{$width}cm" svg:height="{$height}cm" draw:z-index="3"><draw:image xlink:href="Pictures/$fileSafe" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame>
IMG;
    $this->images[$value] = $file;
    if (!in_array($file, $this->manifestVars, TRUE)) {
      $this->manifestVars[] = $file;
    }
    $this->setVars($key, $xml, FALSE);
    return $this;
  }

  /**
   * Shortcut to retrieve a child.
   *
   * @param string $prop
   *   The name of the child segment to retrieve.
   *
   * @return Segment
   *   The child segment instance if it exists.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   If the child segment does not exist.
   */
  public function __get(string $prop): Segment {
    if (array_key_exists($prop, $this->children)) {
      return $this->children[$prop];
    }
    else {
      throw new SegmentException('child ' . $prop . ' does not exist');
    }
  }

  /**
   * Proxy for setVars.
   *
   * @param string $meth
   *   The method name being called.
   * @param array<int|string, mixed> $args
   *   The arguments passed to the method.
   *
   * @return Segment
   *   The current segment instance after setting variables.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   If the method or variable does not exist.
   */
  public function __call(string $meth, array $args): Segment {
    try {
      array_unshift($args, $meth);
      return call_user_func_array([$this, 'setVars'], $args);
    }
    catch (SegmentException $e) {
      throw new SegmentException("method $meth nor var $meth exist", 0, $e);
    }
  }

  /**
   * Retrieve the parsed XML content.
   *
   * @return string
   *   The parsed XML content of the segment.
   */
  public function getXmlParsed(): string {
    return $this->xmlParsed;
  }

  /**
   * Create a new child segment.
   *
   * @param string $name
   *   Name of the child segment.
   *
   * @return Segment
   *   The child segment with the specified name.
   *
   * @throws \Odtphp\Exceptions\SegmentException
   *   If the segment does not exist.
   */
  public function setSegment(string $name): Segment {
    if (!isset($this->children[$name])) {
      throw new SegmentException("Segment '$name' does not exist");
    }
    return $this->children[$name];
  }

  /**
   * Retrieve the XML content of the segment.
   *
   * @return string
   *   The original XML content of the segment.
   */
  public function getXml(): string {
    return $this->xml;
  }

  /**
   * Retrieve the segment's children.
   *
   * @return Segment[]
   *   An array of child segments.
   */
  public function getChildren(): array {
    return $this->children;
  }

  /**
   * Retrieve the segment's variables.
   *
   * @return array<string, string>
   *   An array of variables in the segment.
   */
  public function getVars(): array {
    return $this->vars;
  }

  /**
   * Retrieve the manifest entries for images in this segment.
   *
   * Used by Odf::mergeSegment() to copy entries into the document-level
   * manifest list without direct access to the protected property.
   *
   * @return array<int, string>
   *   List of archive filenames to register in the manifest.
   */
  public function getManifestVars(): array {
    return $this->manifestVars;
  }

  /**
   * Retrieve the images referenced in this segment.
   *
   * Keyed by source path; value is the archive filename. Used by Odf to
   * batch-add all segment images in saveInternal() instead of opening the
   * ZIP on every merge() call.
   *
   * @return array<string, string>
   *   Map of source path => archive filename.
   */
  public function getImages(): array {
    return $this->images;
  }

}
