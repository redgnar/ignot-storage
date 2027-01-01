<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** What a dry run says would become of the first objects. */
final readonly class Trial
{
    /**
     * @param array<string, int> $emptied the number of objects that would lose the value of a field, by its name
     * @param list<string> $findings what is wrong with those that do not pass
     * @param list<string> $closed the profiles that would open nothing of the type any more
     * @param list<string> $opened the fields a profile would begin to show, with its name
     */
    public function __construct(
        public int $lookedAt,
        public bool $more,
        public int $failed,
        public array $emptied,
        public array $findings,
        public array $closed,
        public array $opened,
    ) {}

    public static function read(Answer $answer): self
    {
        $emptied = $findings = $closed = $opened = [];

        foreach ($answer->list('emptied') as $one) {
            $emptied[$one->text('field')] = $one->number('objects');
        }

        foreach ($answer->list('findings') as $one) {
            $findings[] = \sprintf('%s: %s, %d objects', $one->text('field'), $one->text('code'), $one->number('objects'));
        }

        foreach ($answer->list('profiles') as $one) {
            if ($one->list('findings') !== []) {
                $closed[] = $one->text('name');
            }

            foreach ($one->list('shows_more') as $more) {
                $opened[] = \sprintf('%s to %s: %s', $more->text('field'), $one->text('name'), $more->text('message'));
            }
        }

        return new self(
            $answer->number('looked_at'),
            $answer->isTrue('more'),
            $answer->number('failed'),
            $emptied,
            $findings,
            $closed,
            $opened,
        );
    }
}
