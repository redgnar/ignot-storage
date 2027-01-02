<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\DefinitionDirectories;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\SentFile;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Asks a store what a directory would change. */
final readonly class PlanDirectory
{
    public function __construct(private RemoteStores $stores, private DefinitionDirectories $directories) {}

    /**
     * @throws DirectoryNotUsable also when there is nothing in it: its path is mistyped then, and not everything done
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function __invoke(StoreAddress $address, DirectoryPath $path): StorePlan
    {
        $directory = $this->directories->at($path);
        $files = [];
        $findings = new DefinitionFindings();

        foreach ($directory->paths() as $one) {
            $definition = $directory->read($one) ?? throw DirectoryNotUsable::at($one->value, 'It is gone.');
            $files[] = new SentFile($one, $definition);

            if (!$definition->isJson()) {
                $findings = $findings->and(DefinitionFindings::at($one, ErrorReport::of(new MappingError(JsonPointer::root(), 'source.malformed_json', 'It is not JSON.', null))));
            }
        }

        if ($files === []) {
            throw DirectoryNotUsable::at($path->value, 'There are no types, profiles or migrations in it.');
        }

        $plan = $this->stores->at($address)->plan(new SentFiles(...$files));

        return $plan->withFindings($findings->and($plan->findings->notAbout($findings)));
    }
}
