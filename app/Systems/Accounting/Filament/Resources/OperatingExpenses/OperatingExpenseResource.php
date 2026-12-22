<?php

namespace App\Systems\Accounting\Filament\Resources\OperatingExpenses;

use App\Filament\ProofPicture;
use App\Link\Refs;
use App\Support\Act;
use App\Support\Proofs;
use App\Support\Staff;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Models\OperatingExpense;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class OperatingExpenseResource extends Resource
{
    protected static ?string $model = OperatingExpense::class;

    protected static ?string $modelLabel = 'expense';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static string|\UnitEnum|null $navigationGroup = 'Running costs';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('category')->options(OperatingExpense::CATEGORIES)->required()->native(false),
            Select::make('location_ref')->label('Location')->required()->searchable()->options(fn () => Refs::options('accounting', 'location'))
                ->default(fn () => Staff::locationId()),
            TextInput::make('description')->required()->maxLength(255),
            TextInput::make('amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
            DatePicker::make('incurred_at')->label('Date')->required()->default(today())->maxDate(today()),
            TextInput::make('reference')->label('Receipt / reference number')->maxLength(80),
            ProofPicture::upload('Receipt picture (optional)')->columnSpanFull()
                ->helperText(fn (?OperatingExpense $record) => $record?->proof_path
                    ? 'A picture is already added. Choose a new one only to replace it.' : 'Take a photo of the receipt or choose a file. JPG, PNG or WebP, up to 5 MB.'),
        ]);
    }

    /** Saves the receipt picture (if any) and runs $save with its path; a refused picture keeps the form open. */
    public static function withPicture(Action $action, array $data, callable $save): mixed
    {
        $picture = $data['proof'] ?? null;
        unset($data['proof']);
        try {
            return Proofs::with('accounting', $picture, fn (?string $path) => $save($data, $path));
        } catch (ValidationException $e) {
            Notification::make()->title('Not saved')->body(implode(' ', Arr::flatten($e->errors())))->danger()->send();
            $action->halt();
        }
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('incurred_at')->label('Date')->date()->sortable(),
            TextColumn::make('category')->badge()->formatStateUsing(fn ($state) => OperatingExpense::CATEGORIES[$state]),
            TextColumn::make('location_ref')->label('Location')->formatStateUsing(fn ($state) => Refs::name('accounting', 'location', $state)),
            TextColumn::make('description')->searchable()->wrap(),
            TextColumn::make('amount')->money('MYR', locale: 'ms_MY')->alignEnd()->sortable(),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => OperatingExpense::STATUSES[$state])
                ->color(fn ($state) => match ($state) {
                    'approved' => 'success', 'rejected' => 'danger', default => 'warning'
                }),
            IconColumn::make('proof_path')->label('Receipt')->boolean()->state(fn (OperatingExpense $r) => filled($r->proof_path))
                ->trueIcon('heroicon-o-photo')->falseIcon('heroicon-o-minus')->falseColor('gray'),
            TextColumn::make('rejection_reason')->label('Rejected because')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('status')->options(OperatingExpense::STATUSES),
            SelectFilter::make('category')->options(OperatingExpense::CATEGORIES),
            SelectFilter::make('location_ref')->label('Location')->options(fn () => Refs::options('accounting', 'location'))->searchable(),
        ])->recordActions([
            ProofPicture::action(fn () => 'No receipt picture was added.')->label('Receipt'),
            Action::make('approve')->icon('heroicon-o-check')->color('success')->requiresConfirmation()
                ->visible(fn (OperatingExpense $r) => $r->status === 'submitted' && Staff::isManager())
                ->action(fn (OperatingExpense $r) => Act::run(fn () => Bills::approveExpense($r, Staff::id()), 'Expense approved')),
            Action::make('reject')->icon('heroicon-o-x-mark')->color('danger')
                ->visible(fn (OperatingExpense $r) => $r->status === 'submitted' && Staff::isManager())
                ->schema([Textarea::make('reason')->required()->maxLength(500)])
                ->action(fn (OperatingExpense $r, array $data) => Act::run(fn () => Bills::rejectExpense($r, Staff::id(), $data['reason']), 'Expense rejected')),
            EditAction::make()->visible(fn (OperatingExpense $r) => $r->status === 'submitted')
                ->using(fn (EditAction $action, OperatingExpense $record, array $data) => self::withPicture($action, $data,
                    fn (array $data, ?string $path) => Bills::updateExpense($record, $data, $path))),
        ])->defaultSort('incurred_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageOperatingExpenses::route('/')];
    }
}
