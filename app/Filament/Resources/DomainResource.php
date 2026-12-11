<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DomainInvoicesRelationManagerResource\RelationManagers\DomainResourceRelationManager;
use App\Filament\Resources\DomainResource\Pages;
use App\Filament\Support\InvoiceTermInput;
use App\Jobs\GenerateInvoice;
use App\Models\Domain;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Parallax\FilamentComments\Tables\Actions\CommentsAction;

class DomainResource extends Resource
{
    protected static ?string $model = Domain::class;

    protected static ?string $navigationGroup = 'Domain & Hosting';

    protected static ?string $navigationIcon = 'heroicon-o-at-symbol';

    protected static ?string $recordTitleAttribute = 'tld';

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Expiry' => $record->expiry_date->format(config('app.date_format')),
            'Archived' => $record->isArchived() ? 'Yes' : 'No',
        ];
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('index')
                    ->label('#')
                    ->rowIndex(),
                Tables\Columns\TextColumn::make('tld')
                    ->label('TLD')
                    ->searchable(),
                Tables\Columns\TextColumn::make('expiry_date')
                    ->label('Expiry')
                    ->searchable()
                    ->dateTime('d-m-Y')
                    ->sortable(),
                IconColumn::make('is_invoiced')
                    ->boolean(),
                TextColumn::make('last_invoiced_date')
                    ->dateTime('d-m-Y'),
            ])
            ->defaultSort('expiry_date', 'DESC')
            ->filters([
                SelectFilter::make('ignored')
                    ->label('Archive Status')
                    ->placeholder('All')
                    ->options([
                        'unignored' => 'Active Only',
                        'ignored' => 'Only Archived',
                    ])
                    ->default('unignored')
                    ->query(function (Builder $query, array $data) {
                        return match ($data['value'] ?? null) {
                            'ignored' => $query->whereNotNull('ignored_at'),
                            'unignored' => $query->whereNull('ignored_at'),
                            default => $query,
                        };
                    }),
                Filter::make('expiry_date_range')
                    ->form([
                        Forms\Components\DatePicker::make('expiry_date_from')
                            ->label('Expiry From')
                            ->placeholder('Select Start Date'),
                        Forms\Components\DatePicker::make('expiry_date_to')
                            ->label('Expiry To')
                            ->placeholder('Select End Date'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['expiry_date_from'], fn($q, $date) => $q->whereDate('expiry_date', '>=', $date))
                            ->when($data['expiry_date_to'], fn($q, $date) => $q->whereDate('expiry_date', '<=', $date));
                    })
                    ->label('Expiry Date Range'),
            ])
            ->actions([
                // Tables\Actions\EditAction::make(),
                Action::make('sync')
                    ->label('Refresh')
                    ->action(fn(Domain $domain) => $domain->sync())
                    ->color('success'),

                CommentsAction::make(),

                Action::make('doArchive')
                    ->label('Archive')
                    ->icon('heroicon-o-archive-box')
                    ->form([
                        Forms\Components\Textarea::make('remark')
                            ->label('Remark')
                            ->helperText('Why this domain is being archived. Kept with the record.')
                            ->required()
                            ->rows(3)
                            ->maxLength(500),
                    ])
                    ->action(fn(Domain $domain, array $data) => $domain->archive($data['remark']))
                    ->visible(fn(Domain $domain) => !$domain->isArchived())
                    ->color('danger'),

                Action::make('doUnarchive')
                    ->label('Unarchive')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->requiresConfirmation()
                    ->modalDescription('It returns to the active lists and the renewal reminders. The archive remark is cleared.')
                    ->action(fn(Domain $domain) => $domain->unarchive())
                    ->visible(fn(Domain $domain) => $domain->isArchived())
                    ->color('warning'),

                // Action button for the Generate Invoice button, if the domain is not invoiced and refresh row when clicked
                Action::make('generateInvoice')
                    ->label('Generate Invoice')
                    // Previous invoice is older than 1 year and client is already exist
                    ->visible(fn(Domain $domain) => $domain->dueForRenewal())
                    ->color('success')
                    ->form([InvoiceTermInput::make()])
                    ->action(function (Domain $domain, array $data) {
                        GenerateInvoice::dispatch(
                            [$domain, $domain->hosting ?? null],
                            $domain->expiry_date->subYear(),
                            [],
                            null,
                            [],
                            (int) ($data['term'] ?? 0)
                        );
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\BulkAction::make('generateInvoices')
                        ->label('Generate Invoices')
                        ->icon('heroicon-o-document-text')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Generate Invoices for Selected Domains')
                        ->modalDescription('This will create invoices for the selected domains grouped by client. Each domain\'s hosting will be included if it exists.')
                        ->form([InvoiceTermInput::make()])
                        ->action(function ($records, array $data) {
                            $term = (int) ($data['term'] ?? 0);

                            // Group domains by client_id
                            $groupedByClient = $records->groupBy('client_id');

                            $invoiceCount = 0;
                            foreach ($groupedByClient as $clientId => $domains) {
                                if (!$clientId) {
                                    continue; // Skip domains without a client
                                }

                                // Collect items for this client (domains + their hosting)
                                $items = [];
                                foreach ($domains as $domain) {
                                    $items[] = $domain;
                                    if ($domain->hosting) {
                                        $items[] = $domain->hosting;
                                    }
                                }

                                // Get the earliest expiry date from the domains for this client
                                $earliestExpiryDate = $domains->min('expiry_date');
                                $invoiceDate = \Carbon\Carbon::parse($earliestExpiryDate)->subYear();

                                // Dispatch the job
                                GenerateInvoice::dispatch($items, $invoiceDate, [], null, [], $term);
                                $invoiceCount++;
                            }

                            // Show success notification
                            \Filament\Notifications\Notification::make()
                                ->title('Invoices Generated')
                                ->body("Successfully queued {$invoiceCount} invoice(s) for generation.")
                                ->success()
                                ->send();
                        }),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            DomainResourceRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDomains::route('/'),
            'create' => Pages\CreateDomain::route('/create'),
            'edit' => Pages\EditDomain::route('/{record}/edit'),
        ];
    }
}
