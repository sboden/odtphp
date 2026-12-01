<?php

declare(strict_types=1);

namespace Odtphp;

/**
 * Iterator for ODT document segments.
 *
 * Provides iteration functionality over document segments
 * implementing both RecursiveIterator and Countable interfaces.
 *
 * @implements \RecursiveIterator<int, Segment>
 */
class SegmentIterator implements \RecursiveIterator, \Countable {
  /**
   * Current position in the iterator.
   */
  private int $position = 0;

  /**
   * Segments re-indexed to sequential integers for positional access.
   *
   * @var array<int, Segment>
   */
  private array $segments;

  /**
   * Initialize segment iterator.
   *
   * @param array<string, Segment> $source
   *   Array of segments to iterate over (may be string-keyed by segment name).
   */
  public function __construct(array $source) {
    // Re-index to sequential integers so positional access in current()/valid()
    // works regardless of whether the original array uses string or int keys.
    $this->segments = array_values($source);
  }

  /**
   * Reset iterator position.
   */
  public function rewind(): void {
    $this->position = 0;
  }

  /**
   * Get current segment.
   */
  public function current(): Segment {
    return $this->segments[$this->position];
  }

  /**
   * Get current position.
   */
  public function key(): int {
    return $this->position;
  }

  /**
   * Move to next segment.
   */
  public function next(): void {
    ++$this->position;
  }

  /**
   * Check if current position is valid.
   */
  public function valid(): bool {
    return isset($this->segments[$this->position]);
  }

  /**
   * Check if the current segment has child segments.
   */
  public function hasChildren(): bool {
    return $this->current()->hasChildren();
  }

  /**
   * Get an iterator over the child segments of the current segment.
   */
  public function getChildren(): self {
    return new self($this->current()->getChildren());
  }

  /**
   * Get total number of segments.
   */
  public function count(): int {
    return count($this->segments);
  }

}
