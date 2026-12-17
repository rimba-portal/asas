<?php

declare(strict_types=1);

namespace Rimba\Base\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Rimba\Base\Contracts\AfterJsonSeed;
use Rimba\Base\Services\GetModelInfo;
use RuntimeException;
use Throwable;

class JsonSeedThruModel extends Seeder
{
    protected int $totalCount = 0;

    protected int $createdCount = 0;

    protected int $updatedCount = 0;

    protected int $skippedCount = 0;

    public function __construct(
        protected ?string $directoryPath = null,
    ) {}

    public function run(): void
    {
        $directoryPath = $this->directoryPath
            ?? database_path('seeds');

        if (! File::exists($directoryPath)) {
            $this->command?->error(
                "Directory not found: {$directoryPath}"
            );

            return;
        }

        $files = File::files($directoryPath);
        usort($files, fn ($left, $right): int => strcmp($left->getFilename(), $right->getFilename()));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'json') {
                continue;
            }

            try {
                $decoded = json_decode(File::get($file->getRealPath()), false, 512, JSON_THROW_ON_ERROR);
                if (! is_object($decoded)) {
                    throw new RuntimeException('The top-level JSON value must be an object.');
                }

                foreach ($decoded as $tableName => $rows) {
                    if (! is_object($rows) && (! is_array($rows) || array_filter($rows, fn ($row): bool => ! is_object($row)))) {
                        throw new RuntimeException("Table '{$tableName}' must contain an object or a list of objects.");
                    }
                }

                $json = json_decode(File::get($file->getRealPath()), true, 512, JSON_THROW_ON_ERROR);
                DB::transaction(function () use ($json, $file): void {
                    $this->seedFile($json, $file->getFilename());
                });
            } catch (Throwable $exception) {
                throw new RuntimeException("JSON seed file '{$file->getFilename()}': ".$exception->getMessage(), 0, $exception);
            }
        }

        $this->command?->info(
            'JSON seeding completed successfully.'
        );
    }

    protected function seedFile(array $json, string $filename): void
    {
        foreach ($json as $tableName => $rows) {

            if (! Schema::hasTable($tableName)) {

                $this->command?->warn(
                    "Skipping table '{$tableName}' - table not found."
                );

                continue;
            }

            $modelClass = GetModelInfo::findByTable(
                $tableName
            );

            if (! $modelClass) {

                $this->command?->warn(
                    "Skipping table '{$tableName}' - model not found."
                );

                continue;
            }

            if (! $this->isList($rows)) {
                $rows = [$rows];
            }

            $this->command?->info(
                sprintf(
                    "Model seeding table '%s' using %s...",
                    $tableName,
                    $modelClass
                )
            );

            $beforeTotal = $this->totalCount;
            $beforeCreated = $this->createdCount;
            $beforeUpdated = $this->updatedCount;
            $beforeSkipped = $this->skippedCount;

            foreach ($rows as $index => $row) {
                try {
                    $this->seedRow($modelClass, $row);
                } catch (Throwable $exception) {
                    throw new RuntimeException("Table '{$tableName}', row ".($index + 1).': '.$exception->getMessage(), 0, $exception);
                }
            }

            // $this->command?->warn("Done: {$file->getFilename()}");
            $this->command?->warn(sprintf(
                'Done: %s -> Rows=%d Created=%d Updated=%d Skipped=%d',
                $filename,
                $this->totalCount - $beforeTotal,
                $this->createdCount - $beforeCreated,
                $this->updatedCount - $beforeUpdated,
                $this->skippedCount - $beforeSkipped,
            ));
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    protected function seedRow(
        string $modelClass,
        array $row
    ): Model {
        $payload = $row;
        /** @var Model $model */
        $model = new $modelClass;

        [
            $attributes,
            $relations,
        ] = $this->splitAttributesAndRelations(
            $model,
            $row
        );

        $attributes = $this->resolveSeedMappings(
            $model,
            $attributes
        );

        $uniqueBy = static::guessUnique($model, $attributes);

        /*
    |--------------------------------------------------------------------------
    | Create if no unique key found
    |--------------------------------------------------------------------------
    */
        if ($uniqueBy === []) {

            $record = $modelClass::query()->create(
                $attributes
            );

            $this->createdCount++;
            $this->totalCount++;
        } else {

            /*
        |--------------------------------------------------------------------------
        | Find existing
        |--------------------------------------------------------------------------
        */
            $record = $modelClass::query()
                ->where($uniqueBy)
                ->first();

            /*
        |--------------------------------------------------------------------------
        | Create
        |--------------------------------------------------------------------------
        */
            if (! $record) {

                $record = $modelClass::query()->create(
                    $attributes
                );

                $this->createdCount++;
            }

            /*
        |--------------------------------------------------------------------------
        | Update only if changed
        |--------------------------------------------------------------------------
        */ else {

                $record->fill(
                    $attributes
                );

                if ($record->isDirty()) {

                    $record->save();

                    $this->updatedCount++;
                } else {

                    $this->skippedCount++;
                }
            }

            $this->totalCount++;
        }

        foreach ($relations as $relationName => $items) {

            $this->seedRelation(
                $record,
                $relationName,
                $items
            );
        }

        if ($record instanceof AfterJsonSeed) {
            $record->afterJsonSeed($payload);
        }

        return $record;
    }

    protected function seedRelation(
        Model $parent,
        string $relationName,
        array $items
    ): void {

        if (! $this->isList($items)) {
            $items = [$items];
        }

        $relation = $parent->{$relationName}();

        $relatedModel = $relation->getRelated();

        foreach ($items as $index => $item) {

            if (! is_array($item)) {
                throw new RuntimeException("Relation '{$relationName}', row ".($index + 1).' must be an object.');
            }

            [
                $attributes,
                $nestedRelations,
            ] = $this->splitAttributesAndRelations(
                $relatedModel,
                $item
            );

            /*
        |--------------------------------------------------------------------------
        | Inject Relationship Keys
        |--------------------------------------------------------------------------
        */
            switch (true) {

                /*
            |--------------------------------------------------------------------------
            | HasOne / HasMany
            |--------------------------------------------------------------------------
            */
                case $relation instanceof HasOne:
                case $relation instanceof HasMany:

                    $attributes[$relation->getForeignKeyName()] = $parent->getKey();

                    break;

                    /*
            |--------------------------------------------------------------------------
            | MorphOne / MorphMany
            |--------------------------------------------------------------------------
            */
                case $relation instanceof MorphOne:
                case $relation instanceof MorphMany:

                    $attributes[$relation->getForeignKeyName()] = $parent->getKey();

                    $attributes[$relation->getMorphType()] = $parent->getMorphClass();

                    break;
            }

            try {
                $record = $this->seedRow(
                    $relatedModel::class,
                    array_merge($attributes, $nestedRelations)
                );
            } catch (Throwable $exception) {
                throw new RuntimeException("Relation '{$relationName}', row ".($index + 1).': '.$exception->getMessage(), 0, $exception);
            }

            if ($relation instanceof BelongsToMany) {
                $relation->syncWithoutDetaching([
                    $record->getKey(),
                ]);
            }
        }
    }

    protected function splitAttributesAndRelations(
        Model $model,
        array $row
    ): array {

        $attributes = [];
        $relations = [];

        foreach ($row as $key => $value) {

            if (
                is_array($value) &&
                method_exists($model, $key) &&
                $this->isRelation($model, $key)
            ) {
                $relations[$key] = $value;

                continue;
            }

            $attributes[$key] = $value;
        }

        return [
            $attributes,
            $relations,
        ];
    }

    protected function isRelation(
        Model $model,
        string $method
    ): bool {

        try {
            return $model->{$method}()
                instanceof Relation;
        } catch (Throwable) {
            return false;
        }
    }

    protected static function guessUnique(
        Model $model,
        array $attributes
    ): array {

        $table = $model->getTable();

        foreach (
            Schema::getIndexes($table) as $index
        ) {

            if ($index['primary'] ?? false) {
                continue;
            }

            if (! ($index['unique'] ?? false)) {
                continue;
            }

            $columns = $index['columns'] ?? [];

            if (
                empty(array_diff(
                    $columns,
                    array_keys($attributes)
                ))
            ) {

                return collect($columns)
                    ->mapWithKeys(
                        fn ($column): array => [
                            $column => $attributes[$column],
                        ]
                    )
                    ->all();
            }
        }

        return [];
    }

    protected function resolveSeedMappings(
        Model $model,
        array $attributes
    ): array {

        // 1. Handle explicit, static model-defined mappings first
        if (method_exists($model, 'seedMappings')) {
            $mappings = $model::seedMappings();

            foreach ($mappings as $key => $resolver) {
                if (! array_key_exists($key, $attributes)) {
                    continue;
                }

                $value = $attributes[$key];
                unset($attributes[$key]);

                $attributes = array_merge(
                    $attributes,
                    $resolver($value)
                );
            }
        }
        // 2. Handle special lookup for "staff_@sid"
        if (array_key_exists('staff_@sid', $attributes)) {
            $attributes = $this->resolveStaffSidLookup($model, $attributes);
        }

        // 3. Handle dynamic lookups (e.g., "course_@code" or "learning_module_@code")
        foreach ($attributes as $key => $value) {
            // Match pattern: "{relation_name}_@__{lookup_column}"
            if (preg_match('/^([a-zA-Z0-9_]+)_@([a-zA-Z0-9_]+)$/', $key, $matches)) {
                $relationName = Str::camel($matches[1]); // e.g., "course" or "learningModule"
                $lookupColumn = $matches[2];                                 // e.g., "code"

                $description = "Relation '{$relationName}', lookup '{$lookupColumn}' = ".json_encode($value);
                if (! method_exists($model, $relationName)) {
                    throw new RuntimeException($description.': relation does not exist.');
                }

                $relation = $model->{$relationName}();
                if (! $relation instanceof BelongsTo) {
                    throw new RuntimeException($description.': expected a belongs-to relation.');
                }

                try {
                    $related = $relation->getRelated()->newQuery()->where($lookupColumn, $value)->sole();
                } catch (Throwable $exception) {
                    throw new RuntimeException($description.': lookup failed or was ambiguous.', 0, $exception);
                }

                $attributes[$relation->getForeignKeyName()] = $related->getAttribute($relation->getOwnerKeyName());
                unset($attributes[$key]);
            } elseif (str_contains($key, '_@') || (str_ends_with($key, '_ref') && ! Schema::hasColumn($model->getTable(), $key))) {
                throw new RuntimeException("Unknown seed reference '{$key}' on table '{$model->getTable()}'.");
            }
        }

        return $attributes;
    }

    private function resolveStaffSidLookup(
        Model $model,
        array $attributes
    ): array {

        $sid = $attributes['staff_@sid'];
        unset($attributes['staff_@sid']);

        $description = "Special lookup 'staff_@sid' = ".json_encode($sid);

        // Check staff table first
        $staffId = DB::table('staff')
            ->where('staff_no', $sid)
            ->value('id');

        // Fallback to person_attributes if not found in staff
        if ($staffId === null) {
            $staffId = DB::table('person_attributes')
                ->where('key', 'staff_old_number')
                ->where('value', $sid)
                ->value('attributable_id');
        }

        // Allow unresolved staff references to remain NULL.
        if ($staffId === null) {
            $attributes['staff_id'] = null;

            return $attributes;
        }

        // Determine foreign key via 'staff' relation if defined, otherwise default to 'staff_id'
        $foreignKey = method_exists($model, 'staff') && ($model->staff() instanceof BelongsTo)
            ? $model->staff()->getForeignKeyName()
            : 'staff_id';

        $attributes[$foreignKey] = $staffId;

        return $attributes;
    }

    protected function isList(
        array $array
    ): bool {

        return array_is_list($array);
    }
}
