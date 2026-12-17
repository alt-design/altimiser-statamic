<?php

namespace AltDesign\Altimiser\Applying;

use stdClass;

/**
 * Adds properties to a block of structured data that is already stored.
 *
 * The block is a template. A scan reads what it rendered to, with the title and
 * the dates filled in, so writing back what the scan saw would fix those values
 * on every page sharing it. Only the new properties travel, and they are added
 * to the stored text, whose variables are never evaluated here: Antlers inside a
 * JSON string is still JSON.
 */
class SchemaMerger
{
    /**
     * The stored block with the properties added to its node of this type, or
     * exactly as it was where it already has them.
     *
     * @param  string  $type  the schema.org type of the node to add to, without a prefix
     * @param  ?string  $id  the node's @id as the scan saw it, where it has one
     * @param  string  $additions  a JSON object of the properties to add
     *
     * @throws CannotMergeMarkup
     */
    public function merge(string $stored, string $type, ?string $id, string $additions): string
    {
        $properties = json_decode($additions);

        if (! $properties instanceof stdClass || get_object_vars($properties) === []) {
            throw new CannotMergeMarkup('bad_suggestion', 'The suggestion is not a set of properties that can be added.');
        }

        $block = json_decode($stored);

        if (! is_array($block) && ! $block instanceof stdClass) {
            throw new CannotMergeMarkup(
                'markup_not_json',
                'The markup on this page has a loop or a conditional in it, so it cannot be added to safely. It needs editing by hand.',
            );
        }

        if (! $this->add($this->node($block, $type, $id), $properties)) {
            return $stored;
        }

        return $this->laidOutLike($stored, $block);
    }

    /**
     * The block as text, on one line or indented as the stored one is, so the
     * commit shows what was added rather than every line of it moving.
     *
     * @param  array<mixed>|stdClass  $block
     */
    private function laidOutLike(string $stored, array|stdClass $block): string
    {
        $options = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        if (preg_match('/\n([ \t]+)\S/', $stored, $firstIndented) !== 1) {
            return (string) json_encode($block, $options);
        }

        return (string) preg_replace_callback(
            '/^(?: {4})+/m',
            fn (array $indent): string => str_repeat($firstIndented[1], intdiv(strlen($indent[0]), 4)),
            (string) json_encode($block, $options | JSON_PRETTY_PRINT),
        );
    }

    /**
     * The one node the properties belong to.
     *
     * @param  array<mixed>|stdClass  $block
     *
     * @throws CannotMergeMarkup
     */
    private function node(array|stdClass $block, string $type, ?string $id): stdClass
    {
        $ofType = array_values(array_filter(
            iterator_to_array($this->nodes($block), false),
            fn (stdClass $node): bool => in_array($type, $this->types($node), true),
        ));

        $identified = array_values(array_filter($ofType, fn (stdClass $node): bool => $id !== null && ($node->{'@id'} ?? null) === $id));

        $candidates = $identified !== [] ? $identified : array_values(array_filter(
            $ofType,
            fn (stdClass $node): bool => $id === null || ! isset($node->{'@id'}) || str_contains((string) $node->{'@id'}, '{{'),
        ));

        return match (count($candidates)) {
            0 => throw new CannotMergeMarkup(
                'markup_elsewhere',
                "The {$type} markup is not in this page's own field, so a template or another part of the site builds it.",
            ),
            1 => $candidates[0],
            default => throw new CannotMergeMarkup(
                'ambiguous',
                "This page's markup describes more than one {$type}, so adding to one of them would be a guess.",
            ),
        };
    }

    /** @return iterable<int, stdClass> */
    private function nodes(mixed $value): iterable
    {
        if ($value instanceof stdClass && isset($value->{'@type'})) {
            yield $value;
        }

        foreach ($value instanceof stdClass || is_array($value) ? $value : [] as $child) {
            yield from $this->nodes($child);
        }
    }

    /** @return array<int, string> */
    private function types(stdClass $node): array
    {
        return array_map(basename(...), array_filter((array) $node->{'@type'}, is_string(...)));
    }

    /**
     * Whether anything was added. Values already set are never replaced, and a
     * conflict throws before the block is written, so it is all or nothing.
     *
     * @throws CannotMergeMarkup
     */
    private function add(stdClass $node, stdClass $properties): bool
    {
        $added = false;

        foreach (get_object_vars($properties) as $name => $value) {
            $current = $node->{$name} ?? null;

            if (in_array($current, [null, '', []], true)) {
                $node->{$name} = $value;
                $added = true;

                continue;
            }

            if ($current instanceof stdClass && $value instanceof stdClass) {
                $added = $this->add($current, $value) || $added;

                continue;
            }

            if ($current != $value) {
                throw new CannotMergeMarkup(
                    'value_present',
                    "The markup already sets {$name}, so it was left as it is. If the page shows it blank, the value it is given is empty there.",
                );
            }
        }

        return $added;
    }
}
