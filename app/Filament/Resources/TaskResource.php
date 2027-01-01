<?php

namespace App\Filament\Resources;

use App\Filament\Actions\RescheduleTaskAction;
use App\Filament\Resources\TaskResource\Pages;
use App\Filament\Resources\TaskResource\Pages\CalendarTask;
use App\Filament\Resources\TaskResource\RelationManagers\InventoriesRelationManager;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\TaskType;
use App\Rules\KeepsFilledChecklists;
use App\Services\Checklists\ChecklistService;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;

class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationBadgeColor = 'info';

    protected static ?int $navigationSort = 4;

    // protected static string|\UnitEnum|null $navigationGroup = "Tasks";

    // public static function getNavigationGroup(): ?string
    // {
    //     return __(static::$navigationGroup);
    // }

    protected static ?string $recordTitleAttribute = 'description';

    public static function getModelLabel(): string
    {
        return __('Task');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Tasks');
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return static::$navigationBadgeColor;
    }

    public static function getNavigationBadge(): ?string
    {
        static::$navigationBadgeColor = 'info';
        $taskStatusTable = app(TaskStatus::class)->getTable();
        $query = static::getModel()::join(
            $taskStatusTable,
            $taskStatusTable.'.id',
            '=',
            'task_status_id',
        )
            ->where("{$taskStatusTable}.default", true);

        if (! auth()->user()->isAdmin()) {
            $query->where('user_id', auth()->user()->id);
        }

        $count = $query->count();

        if ($count === 0) {
            $query = static::getModel()::join(
                $taskStatusTable,
                $taskStatusTable.'.id',
                '=',
                'task_status_id',
            )
                ->where("{$taskStatusTable}.default", '<>', true)
                ->where("{$taskStatusTable}.completed", '<>', true);
            if (! auth()->user()->isAdmin()) {
                $query->where('user_id', auth()->user()->id);
            }
            $count = $query->count();
            if ($count > 0) {
                static::$navigationBadgeColor = 'primary';
            }
        }

        return $count > 0 ? (string) $count : null;
    }

    public static function getFormDefinition(bool $modal = false): array
    {
        $userIsAdmin = auth()->user()?->isAdmin();
        $formSchema = [
            Group::make()
                ->schema([
                    ($startsAt = DateTimePicker::make('starts_at')
                        ->default(date('Y-m-d H:i'))
                        ->seconds(false)
                        ->translateLabel()),
                    ($endsAt = DateTimePicker::make('ends_at')
                        ->seconds(false)
                        ->translateLabel()),
                ])
                ->columns(2),
            Toggle::make('all_day')
                ->live()
                ->afterStateUpdated(function (string $state, Task $task) use (
                    &$startsAt,
                    &$endsAt,
                ) {
                    if ($state) {
                        $initialDateTime =
                            $startsAt->getState() ??
                            $startsAt->getDefaultState();
                        $carbon = Carbon::parse($initialDateTime);
                        $initialDate = $carbon->format('Y-m-d');
                        $startsAt->state(
                            date(
                                $initialDate.' '.config('app.work_schedule.start'),
                            ),
                        );
                        $endsAt->state(
                            date($initialDate.' '.config('app.work_schedule.end')),
                        );
                    } else {
                        $startsAt->state(
                            $task->exists
                                ? $task->getOriginal('starts_at')
                                : $startsAt->getDefaultState(),
                        );
                        $endsAt->state($task->getOriginal('ends_at'));
                    }
                })
                ->translateLabel()
                ->inline(false),
            Select::make('task_type_id')
                ->label('Type')
                ->searchable()
                ->preload()
                ->required()
                ->translateLabel()
                ->relationship('task_type', 'name')
                ->live()
                ->afterStateUpdated(fn (Set $set, mixed $state) => $set(
                    'checklist_template_id',
                    TaskType::query()->whereKey($state)->value('checklist_template_id'),
                ))
                ->createOptionForm(
                    auth()->user()?->can('create', TaskType::class) ? TaskTypeResource::getFormDefinition() : null,
                )
                ->editOptionForm(
                    auth()->user()?->can('update', TaskType::class) ? TaskTypeResource::getFormDefinition() : null,
                ),
            Select::make('checklist_template_id')
                ->label('Checklist template')
                ->translateLabel()
                ->searchable()
                ->preload()
                ->relationship('checklist_template', 'name', fn (Builder $query): Builder => $query->where('is_active', true))
                ->disabled(fn (?Task $record): bool => $record?->task_inventories()->whereNotNull('completed_at')->exists() ?? false)
                ->helperText(fn (?Task $record): ?string => $record?->task_inventories()->whereNotNull('completed_at')->exists()
                    ? __('The template cannot be changed after filling a checklist.')
                    : null),
            Select::make('task_status_id')
                ->label('Status')
                ->searchable()
                ->preload()
                ->required()
                ->translateLabel()
                ->default(TaskStatus::getDefaultId())
                ->rule(fn (?Task $record, Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $get): void {
                    if ($record === null || ! TaskStatus::query()->whereKey($value)->where('completed', true)->exists()) {
                        return;
                    }

                    $task = (clone $record)->forceFill(['checklist_template_id' => $get('checklist_template_id') ?? $record->checklist_template_id]);

                    if (app(ChecklistService::class)->hasIncompleteChecklists($task)) {
                        $fail(__('The task cannot be completed until every checklist with required items is filled.'));
                    }
                })
                ->relationship(
                    'task_status',
                    'name',
                    modifyQueryUsing: function (Builder $query) use (
                        $userIsAdmin,
                    ) {
                        if (! $userIsAdmin) {
                            // Without the select, the id of the permission replaces the one of the status.
                            $query->select('task_statuses.*');
                            $query->leftJoin('permission_entities', function (
                                JoinClause $join,
                            ) {
                                $join
                                    ->on(
                                        'task_statuses.id',
                                        '=',
                                        'permission_entities.entity_id',
                                    )
                                    ->where('entity_type', TaskStatus::class);
                            });
                            $query->where(fn (Builder $query) => $query
                                ->whereNull('permission_entities.id')
                                ->orWhere('permission_entities.view', true));
                        }

                        return $query->orderBy('order', 'asc');
                    },
                )
                ->createOptionForm(
                    auth()->user()?->can('create', TaskStatus::class)
                        ? TaskStatusResource::getFormDefinition()
                        : null,
                )
                ->editOptionForm(
                    auth()->user()?->can('update', TaskStatus::class)
                        ? TaskStatusResource::getFormDefinition()
                        : null,
                ),
            TextInput::make('description')->required()->translateLabel(),
            Select::make('user_id')
                ->translateLabel()
                ->searchable()
                ->disabled(! auth()->user()->isAdmin())
                ->default(Auth()->user()->id)
                ->preload()
                ->relationship(
                    'user',
                    'name',
                    modifyQueryUsing: fn (Builder $query): Builder => $query->whereHas(
                        'scopes',
                        fn (Builder $scopes): Builder => $scopes->whereKey(filament()->getTenant()?->getKey()),
                    ),
                ),
            Textarea::make('note')->columnSpanFull()->translateLabel(),
        ];
        if ($modal) {
            $formSchema[] = Select::make('inventories')
                ->translateLabel()
                ->multiple()
                ->searchable()
                ->relationship('inventories', 'summary')
                ->rule(fn (?Task $record): KeepsFilledChecklists => new KeepsFilledChecklists($record))
                ->columnSpanFull();
        }

        return $formSchema;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema(self::getFormDefinition());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                if (! auth()->user()->isAdmin()) {
                    $query->where('user_id', auth()->user()->id);
                }

                return $query->withCount([
                    'task_inventories',
                    'task_inventories as completed_checklists_count' => fn (Builder $taskInventories): Builder => $taskInventories->whereNotNull('completed_at'),
                    'task_inventories as anomalous_checklists_count' => fn (Builder $taskInventories): Builder => $taskInventories->where('has_anomalies', true),
                ]);
            })
            ->columns([
                TextColumn::make('id')
                    ->label('#')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('starts_at')
                    ->date(config('app.datetime_format'))
                    ->translateLabel()
                    ->sortable(),
                TextColumn::make('ends_at')
                    ->date(config('app.datetime_format'))
                    ->translateLabel()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('task_status.name')
                    ->badge()
                    ->color(
                        fn (string $state, Task $task) => $task->task_status
                            ->color,
                    )
                    ->icon(
                        fn (string $state, Task $task) => $task->task_status
                            ->icon,
                    )
                    ->translateLabel()
                    ->sortable(),
                TextColumn::make('task_type.name')
                    ->translateLabel()
                    ->sortable(),
                TextColumn::make('checklist_progress')
                    ->label('Checklist')
                    ->translateLabel()
                    ->badge()
                    ->state(fn (Task $record): ?string => $record->checklist_template_id === null
                        ? null
                        : "{$record->completed_checklists_count}/{$record->task_inventories_count}")
                    ->color(fn (Task $record): string => match (true) {
                        $record->anomalous_checklists_count > 0 => 'danger',
                        $record->completed_checklists_count === $record->task_inventories_count => 'success',
                        default => 'warning',
                    })
                    ->icon(fn (Task $record): ?string => $record->anomalous_checklists_count > 0 ? 'heroicon-o-exclamation-triangle' : null)
                    ->tooltip(fn (Task $record): ?string => $record->anomalous_checklists_count > 0
                        ? trans_choice('{1} :count checklist with anomalies|[2,*] :count checklists with anomalies', $record->anomalous_checklists_count)
                        : null)
                    ->toggleable(),
                TextColumn::make('inventories.summary')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Inventory')
                    ->listWithLineBreaks()
                    ->limitList(1)
                    ->expandableLimitedList()
                    ->wrap()
                    ->translateLabel()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('description')
                    ->wrap()
                    ->translateLabel()
                    ->searchable(isGlobal: true)
                    ->sortable(),
                TextColumn::make('created_at')
                    ->date()
                    ->translateLabel()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->date()
                    ->translateLabel()
                    ->toggleable(isToggledHiddenByDefault: true),

                // TextColumn::make('user.name')
                //     ->wrap()
                //     ->translateLabel()
                //     ->searchable()
                //     ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->persistColumnSearchesInSession()
            ->persistSearchInSession()
            ->filters([
                SelectFilter::make('task_type')
                    ->translateLabel()
                    ->relationship('task_type', 'name'),
                SelectFilter::make('checklist')
                    ->label('Checklist')
                    ->translateLabel()
                    ->options([
                        'anomalies' => __('With anomalies'),
                        'to_do' => __('To fill'),
                        'completed' => __('All filled'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'anomalies' => $query->whereHas('task_inventories', fn (Builder $taskInventories): Builder => $taskInventories->where('has_anomalies', true)),
                        'to_do' => $query->whereNotNull('checklist_template_id')
                            ->whereHas('task_inventories', fn (Builder $taskInventories): Builder => $taskInventories->whereNull('completed_at')),
                        'completed' => $query->whereNotNull('checklist_template_id')
                            ->has('task_inventories')
                            ->whereDoesntHave('task_inventories', fn (Builder $taskInventories): Builder => $taskInventories->whereNull('completed_at')),
                        default => $query,
                    }),
            ])
            ->persistFiltersInSession()
            ->recordUrl(function ($record) {
                // if ($record->trashed()) {
                //     return null;
                // }
                if (auth()->user()->can('update', Task::class)) {
                    return Pages\EditTask::getUrl(['record' => $record]);
                }

                return Pages\ViewTask::getUrl(['record' => $record]);
            })
            ->actions([
                ViewAction::make(),
                EditAction::make(),
                ActionGroup::make([RescheduleTaskAction::make(), DeleteAction::make()]),
            ])
            ->bulkActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getRelations(): array
    {
        return [InventoriesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTasks::route('/'),
            'create' => Pages\CreateTask::route('/create'),
            'edit' => Pages\EditTask::route('/{record}/edit'),
            'view' => Pages\ViewTask::route('/{record}/view'),
            // 'calendar' => CalendarTask::route('/calendar'),
        ];
    }
}
