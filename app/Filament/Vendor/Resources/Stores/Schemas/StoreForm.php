<?php

namespace App\Filament\Vendor\Resources\Stores\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class StoreForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Branch details')
                ->description('A new branch opens active, holding no stock, and is not the main store. Move stock into it from Procurement or an inventory adjustment.')
                ->schema([
                    TextInput::make('name')
                        ->label('Store name')
                        ->required()
                        ->maxLength(80)
                        ->helperText('What your staff call this branch — "Uyo Branch", "Ikot Ekpene Shop".'),

                    // Not editable and not shown on create: HasSlug generates it
                    // from the name, unique within this vendor, so two vendors
                    // can both have a "main-store" without either knowing.
                    TextInput::make('address')
                        ->label('Address')
                        ->maxLength(255)
                        ->helperText('Optional. Shown on the store cards so staff can tell branches apart.'),

                    TextInput::make('phone')
                        ->label('Phone')
                        ->tel()
                        ->maxLength(30)
                        ->helperText('Optional.'),
                ])
                ->columns(1),

            // Settings this branch can hold differently from the rest of the
            // shop. Each one left empty follows the shop's own setting, so a
            // branch nobody has touched behaves exactly as it always did.
            Section::make('Branch settings')
                ->description('Leave a setting on "Follow shop setting" to use what Store Profile says. Pick an option to make this branch different.')
                ->schema([
                    // Between a product's own override and the shop's setting:
                    // a product set to allow or block still decides for itself.
                    Select::make('allow_negative_stock')
                        ->label('Selling below zero stock')
                        ->options([
                            '1' => 'Allow at this branch',
                            '0' => 'Block at this branch',
                        ])
                        ->placeholder(fn (): string => 'Follow shop setting ('.(self::shopAllowsNegative() ? 'allowed' : 'blocked').')')
                        ->formatStateUsing(fn ($state) => $state === null ? null : ($state ? '1' : '0'))
                        ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : (bool) (int) $state)
                        ->helperText('When allowed, this branch\'s till can sell more than your records say it has — shortfalls appear on the Negative Stock report. A product set to allow or block on its own form still decides for itself.'),
                ])
                ->columns(1),
        ]);
    }

    private static function shopAllowsNegative(): bool
    {
        return (bool) filament()->getTenant()?->allow_negative_stock;
    }
}
