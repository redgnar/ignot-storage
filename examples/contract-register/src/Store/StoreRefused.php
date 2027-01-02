<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final class StoreRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $request,
        public readonly int $status,
        public readonly string $answer,
    ) {
        parent::__construct(\sprintf('%s: %d %s', $request, $status, $answer));
    }

    /** @return list<string> in the words of the store */
    public function reasons(): array
    {
        $problem = json_decode($this->answer, true);
        $problem = \is_array($problem) ? $problem : [];
        $messages = array_column($this->errors(), 'message');

        return array_values(array_filter($messages === [] ? [$problem['detail'] ?? null] : $messages, is_string(...)));
    }

    /** @return list<Finding> what is wrong with the content that was sent */
    public function findings(): array
    {
        $findings = [];

        foreach ($this->errors() as $error) {
            if (\is_string($error['pointer'] ?? null) && \is_string($error['message'] ?? null)) {
                $ids = \is_array($error['ids'] ?? null) ? $error['ids'] : [];
                $findings[] = new Finding(
                    $error['pointer'],
                    $error['message'],
                    ($error['code'] ?? null) === 'object.value_taken' && \is_string($ids[0] ?? null) ? $ids[0] : null,
                );
            }
        }

        return $findings;
    }

    /** @return list<Referrers> what keeps an object from being deleted */
    public function referrers(): array
    {
        $referrers = [];

        foreach ($this->errors() as $error) {
            if (($error['code'] ?? null) === 'object.referenced') {
                $answer = Answer::read($error);
                $referrers[] = new Referrers(ObjectType::from($answer->text('type')), $answer->text('field'), 'refuse', $answer->texts('ids'));
            }
        }

        return $referrers;
    }

    /** @param string $code of one of the findings */
    public function has(string $code): bool
    {
        return array_any($this->errors(), static fn(array $error): bool => ($error['code'] ?? null) === $code);
    }

    /** Whether nothing but the filter was wrong, such as a value its field cannot have. */
    public function isAboutTheFilter(): bool
    {
        return $this->isAbout('filter');
    }

    /** @param string $parameter of a list */
    public function isAbout(string $parameter): bool
    {
        $errors = $this->errors();

        return $this->status === 400 && $errors !== [] && array_all($errors, static fn(array $error): bool => ($error['parameter'] ?? null) === $parameter);
    }

    /** @return list<array<mixed>> */
    private function errors(): array
    {
        $problem = json_decode($this->answer, true);
        $errors = \is_array($problem) ? $problem['errors'] ?? null : null;

        return \is_array($errors) ? array_values(array_filter($errors, is_array(...))) : [];
    }
}
