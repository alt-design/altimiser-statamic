<?php

namespace AltDesign\Altimiser\Applying;

use stdClass;
use Throwable;

/**
 * Adds properties to the structured data a page already has.
 *
 * ContentApplier writes a value over the one a scan saw. That cannot work here,
 * because what a scan sees is the markup with this page's values in it and what
 * is stored is the template they came from. So this takes only the properties to
 * add, and reports the whole block before and after so a revert can put it back.
 */
class SchemaApplier implements Applier
{
    use CommitsSavedFiles;

    public function __construct(
        private ContentResolver $content,
        private SchemaMerger $merger,
        private MarkupRenderer $renderer,
        private CollectionSchema $collections,
        private GitRepository $git,
    ) {}

    public function supports(string $check): bool
    {
        return in_array($check, config('altimiser.markup_checks', []), true);
    }

    public function apply(ChangeRequest $change, bool $dryRun): ChangeResult
    {
        if (blank($change->suggestedValue) || (! $change->revert && ! is_string($change->target['node']['type'] ?? null))) {
            return ChangeResult::skipped($change->id, 'no_suggestion', 'There is nothing to add to this page\'s markup, or no record of which part of it to add to.');
        }

        $entry = $this->content->find($change->path()) ?? $this->content->findTerm($change->path());

        if ($entry === null) {
            return ChangeResult::skipped($change->id, 'not_found', "Nothing editable answers to {$change->path()}.");
        }

        $markup = StoredMarkup::for($entry, $this->collections);

        if ($markup === null) {
            return ChangeResult::skipped(
                $change->id,
                'markup_elsewhere',
                'This page\'s markup is not in its own field or its collection\'s, so a template or a blueprint default builds it.',
            );
        }

        try {
            [$block, $leftOut] = $change->revert ? [$this->reverted($change, $markup), []] : $this->completed($change, $markup, $entry);
        } catch (CannotMergeMarkup $exception) {
            return ChangeResult::skipped($change->id, $exception->reason, $exception->getMessage());
        }

        $location = [...$markup->location(), ...($leftOut === [] ? [] : ['left_out' => $leftOut])];

        if ($block === $markup->text()) {
            return ChangeResult::alreadyApplied($change->id, $location, 'The markup already has this.');
        }

        return $this->write($change, $markup, $block, $location, $dryRun);
    }

    /**
     * The stored block with the suggestion added, and the properties left out
     * because this page has nothing to fill them with.
     *
     * One suggestion covers every page of a kind, and an article with no image
     * would otherwise be given an image property holding nothing.
     *
     * @return array{0: string, 1: array<int, string>}
     *
     * @throws CannotMergeMarkup
     */
    private function completed(ChangeRequest $change, StoredMarkup $markup, object $entry): array
    {
        $properties = json_decode((string) $change->suggestedValue);
        $leftOut = [];

        if ($properties instanceof stdClass) {
            $rendered = $this->renderer->render((string) $change->suggestedValue, $entry);

            if ($rendered === null) {
                throw new CannotMergeMarkup('breaks_markup', 'A value on this page has a quotation mark or a line break in it, which would break the markup.');
            }

            foreach (array_keys(get_object_vars($properties)) as $name) {
                if ($this->hasBlank($rendered->{$name} ?? null)) {
                    $leftOut[] = $name;
                    unset($properties->{$name});
                }
            }
        }

        if ($leftOut !== [] && get_object_vars($properties) === []) {
            throw new CannotMergeMarkup('nothing_to_add', 'This page has nothing to give as '.implode(' or ', $leftOut).', because the field it would come from is empty.');
        }

        $node = $change->target['node'];
        $additions = (string) json_encode($properties);
        $block = $this->merger->merge($markup->text(), $node['type'], is_string($node['id'] ?? null) ? $node['id'] : null, $additions);

        if ($block !== $markup->text()) {
            $this->assertRendersOnEveryPage($additions, $markup);
        }

        return [$block, $leftOut];
    }

    /** @throws CannotMergeMarkup */
    private function assertRendersOnEveryPage(string $additions, StoredMarkup $markup): void
    {
        if (! str_contains($additions, '{{')) {
            return;
        }

        foreach ($markup->sharedBy() as $entry) {
            if ($this->renderer->render($additions, $entry) === null) {
                throw new CannotMergeMarkup(
                    'breaks_markup',
                    'The collection shares this markup, and a value on another of its pages has a quotation mark or a line break in it, which would break the markup there.',
                );
            }
        }
    }

    /** @throws CannotMergeMarkup */
    private function reverted(ChangeRequest $change, StoredMarkup $markup): string
    {
        if (trim($markup->text()) !== trim((string) $change->currentValue)) {
            throw new CannotMergeMarkup(
                'value_changed',
                'The markup has changed since this was written, so it was left alone. If Altimiser made the later change, revert that one first.',
            );
        }

        return (string) $change->suggestedValue;
    }

    private function hasBlank(mixed $value): bool
    {
        if ($value instanceof stdClass || is_array($value)) {
            return collect((array) $value)->contains($this->hasBlank(...));
        }

        return $value === null || (is_string($value) && trim($value) === '');
    }

    /** @param array<string, mixed> $location */
    private function write(ChangeRequest $change, StoredMarkup $markup, string $block, array $location, bool $dryRun): ChangeResult
    {
        if ($markup->isKeptByHand()) {
            return ChangeResult::skipped(
                $change->id,
                'collection_file_edited',
                'The collection\'s file has been edited by hand, and saving it would rewrite the whole file. The markup needs adding to its inject by a developer.',
            );
        }

        $file = $markup->file();
        $blocked = $this->gitBlocker($file);

        if ($blocked !== null) {
            return $blocked->withId($change->id);
        }

        if ($dryRun) {
            return ChangeResult::applied($change->id, $location, $markup->text(), $block);
        }

        $headBefore = $this->headBefore($file);

        try {
            $markup->write($block);
        } catch (Throwable $exception) {
            return ChangeResult::failed($change->id, 'write_failed', $exception->getMessage());
        }

        $committed = $this->commitSaved($file, $headBefore, $change);

        if ($committed === null) {
            $markup->restore();

            return ChangeResult::failed($change->id, 'write_failed', "The edit to {$file} could not be committed, so it was put back.");
        }

        return ChangeResult::applied($change->id, [...$location, ...$committed], $markup->text(), $block);
    }
}
