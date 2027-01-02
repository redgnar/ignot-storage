<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\Apply\RunningMigration;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\Apply\TriedMigration;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredMigration;
use App\Application\Definitions\StoredMigrations;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HttpRemoteStore implements RemoteStore
{
    /** How long a step may be silent: one that builds indexes answers when they are built. */
    private const int SECONDS_OF_A_STEP = 6 * 3600;

    public function __construct(private HttpClientInterface $http, private StoreAddress $address, #[\SensitiveParameter] private string $key) {}

    public function definitions(): \Generator
    {
        $cursor = '';

        do {
            $answer = $this->ask('GET', '/definitions?limit=' . PageSize::MAX . ($cursor === '' ? '' : '&cursor=' . rawurlencode($cursor)));

            try {
                foreach ($answer->lists('types') as $type) {
                    yield new StoredType(new TypeName($type->text('name')), TypeVersion::parse($type->text('version')), new DefinitionJson($type->json('definition')), new StoredMigrations(...array_map(
                        static fn(RemoteAnswer $one): StoredMigration => new StoredMigration(TypeVersion::parse($one->text('version')), new DefinitionJson($one->json('from')), new DefinitionJson($one->json('migration'))),
                        $type->lists('migrations'),
                    )), $type->is('is_migrating'));
                }

                foreach ($answer->lists('profiles') as $profile) {
                    yield new StoredProfile(new ProfileName($profile->text('name')), new RevisionNumber($profile->number('revision')), new DefinitionJson($profile->json('profile')));
                }
            } catch (NameNotValid|ValueNotValid) {
                throw StoreRefused::another(200, 'GET /definitions');
            }

            $next = $answer->textOrNull('next');
            $cursor = $next === $cursor ? throw StoreRefused::another(200, 'GET /definitions') : $next;
        } while ($cursor !== null);
    }

    public function plan(SentFiles $files): StorePlan
    {
        $members = ['types' => [], 'profiles' => []];
        $migrations = [];

        foreach ($files as $file) {
            // What is not JSON would make the whole document none. The store takes null for a file nobody can read.
            $member = json_encode($file->path->file(), \JSON_THROW_ON_ERROR) . ':' . ($file->definition->isJson() ? $file->definition->compact() : 'null');

            if ($file->path->kind === DefinitionKind::Migration) {
                $migrations[explode('/', $file->path->name)[0]][] = $member;
            } else {
                $members[$file->path->kind->value][] = $member;
            }
        }

        $members['migrations'] = array_map(static fn(string $type, array $ofType): string => \sprintf('%s:{%s}', json_encode($type, \JSON_THROW_ON_ERROR), implode(',', $ofType)), array_keys($migrations), $migrations);
        $document = array_map(static fn(string $kind, array $ofKind): string => \sprintf('"%s":{%s}', $kind, implode(',', $ofKind)), array_keys($members), $members);
        $answer = $this->ask('POST', '/definitions/plan', '{' . implode(',', $document) . '}');

        try {
            return AnsweredPlan::read($answer, $files);
        } catch (NameNotValid|ValueNotValid) {
            throw StoreRefused::another(200, 'POST /definitions/plan');
        }
    }

    public function define(TypeName $name, DefinitionJson $definition): void
    {
        $this->request('POST', '/types', $definition->text);
    }

    public function change(TypeName $name, DefinitionJson $definition, ExpectedVersion $expected): void
    {
        $this->request('PUT', '/types/' . $name->value, $definition->text, self::expecting($expected));
    }

    public function tryMigration(TypeName $name, DefinitionJson $request, ExpectedVersion $expected): TriedMigration
    {
        $uri = \sprintf('/types/%s/migrations', $name->value);
        $answer = $this->ask('POST', $uri, $request->asDryRun()->text, self::expecting($expected));

        try {
            return AnsweredMigration::tried($name, $answer);
        } catch (NameNotValid) {
            throw StoreRefused::another(200, 'POST ' . $uri);
        }
    }

    public function migrate(TypeName $name, DefinitionJson $request, ExpectedVersion $expected): MigrationId
    {
        $uri = \sprintf('/types/%s/migrations', $name->value);

        try {
            return new MigrationId($this->ask('POST', $uri, $request->text, self::expecting($expected))->text('id'));
        } catch (ValueNotValid) {
            throw StoreRefused::another(202, 'POST ' . $uri);
        }
    }

    public function migration(TypeName $name, MigrationId $id): RunningMigration
    {
        return AnsweredMigration::running($name, $id, $this->ask('GET', \sprintf('/types/%s/migrations/%s', $name->value, $id->value)));
    }

    public function save(ProfileName $name, DefinitionJson $profile, ExpectedRevision $expected): void
    {
        $this->request('PUT', '/profiles/' . $name->value, $profile->text, ['Expected-Revision' => (string) $expected->value]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    private function ask(string $method, string $uri, ?string $body = null, array $headers = []): RemoteAnswer
    {
        [$status, $answer] = $this->request($method, $uri, $body, $headers);

        return RemoteAnswer::of($status, self::named($method, $uri), $answer);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{int, string} the status and the body
     *
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    private function request(string $method, string $uri, ?string $body = null, array $headers = []): array
    {
        $options = ['headers' => $headers + ($this->key === '' ? [] : ['Application-Key' => $this->key])];

        if ($body !== null) {
            $options = ['body' => $body, 'timeout' => self::SECONDS_OF_A_STEP, 'headers' => $options['headers'] + ['Content-Type' => 'application/json']];
        }

        try {
            // Followed, a redirect would take the key along to another place.
            $response = $this->http->request($method, $this->address->value . $uri, ['max_redirects' => 0] + $options);
            $status = $response->getStatusCode();
            $answer = $response->getContent(false);
        } catch (TransportExceptionInterface $failure) {
            throw StoreNotReached::at($this->address, $failure);
        }

        return match (true) {
            $status === 412 => throw StoreHasChanged::before(self::named($method, $uri)),
            $status >= 300 => throw RemoteAnswer::refusal($status, self::named($method, $uri), $answer),
            default => [$status, $answer],
        };
    }

    /** @return array<string, string> */
    private static function expecting(ExpectedVersion $expected): array
    {
        return ['Expected-Version' => $expected->value->toString()];
    }

    private static function named(string $method, string $uri): string
    {
        return $method . ' ' . explode('?', $uri)[0];
    }
}
