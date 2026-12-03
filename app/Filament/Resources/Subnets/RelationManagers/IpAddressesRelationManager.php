<?php

namespace App\Filament\Resources\Subnets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Models\IpAddress;
use App\Models\Subnet;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** The recorded IP addresses of a subnet on its detail page: searchable and filterable like the IP address list, and addresses can be created, edited and deleted in place. */
class IpAddressesRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'ipAddresses';

    protected static ?string $targetResource = IpAddressResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('IP addresses');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return IpAddressResource::form($schema);
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        // Every row belongs to this subnet, so its column and filter would only repeat the page.
        $table->getColumn('subnet.name')?->hidden();
        $table->getFilter('subnet')?->hidden();

        return $table->modelLabel(__('IP address'))->pluralModelLabel(__('IP addresses'))->recordTitleAttribute('address')
            ->emptyStateDescription(__('No IP addresses are recorded in this subnet yet.'))
            ->headerActions([
                CreateAction::make()
                    ->fillForm(fn (): array => $this->newAddressDefaults('static'))
                    ->preserveFormDataWhenCreatingAnother(fn (array $data): array => $this->newAddressDefaults($data['allocation_type'] ?? null, $data['address'] ?? null))
                    ->using(fn (array $data): IpAddress => $this->saveInModal(fn (): IpAddress => IpAddressResource::createRecord($data))),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()->url(fn (IpAddress $record): string => IpAddressResource::getUrl('view', ['record' => $record])),
                    EditAction::make()
                        ->using(fn (IpAddress $record, array $data): IpAddress => $this->saveInModal(fn (): IpAddress => IpAddressResource::updateRecord($record, $data))),
                    DeleteAction::make()
                        ->using(function (IpAddress $record): bool {
                            try {
                                return (bool) $record->delete();
                            } catch (ValidationException) {
                                return false;
                            }
                        })
                        ->failureNotificationTitle(__('This IP address is still assigned to an inventory device. Remove the assignment first.')),
                ])->label(__('Actions'))->button()->color('gray'),
            ])
            ->toolbarActions([BulkActionGroup::make([IpAddressResource::deleteBulkAction()])]);
    }

    /**
     * This subnet with the next free address of the allocation type, like the create page after choosing the subnet.
     *
     * @param  mixed  $justEntered  The address of "Create & create another": the next form is prepared before it is saved, so it is skipped explicitly.
     * @return array<string, mixed>
     */
    private function newAddressDefaults(mixed $type, mixed $justEntered = null): array
    {
        /** @var Subnet $subnet */
        $subnet = $this->getOwnerRecord();
        $type = is_string($type) && isset(IpAddress::ALLOCATION_TYPES[$type]) ? $type : 'static';
        $alsoTaken = is_string($justEntered) && filter_var(trim($justEntered), FILTER_VALIDATE_IP) !== false ? [trim($justEntered)] : [];

        return ['subnet_id' => $subnet->getKey(), 'allocation_type' => $type, 'status' => 'available', 'address' => $subnet->nextAvailableAddress($type, $alsoTaken)];
    }

    /**
     * Shows validation errors of the model (e.g. an address outside the ranges) below the fields of the open modal.
     *
     * @param  Closure(): IpAddress  $save
     */
    private function saveInModal(Closure $save): IpAddress
    {
        try {
            return $save();
        } catch (ValidationException $exception) {
            $prefix = $this->getSchema('mountedActionSchema'.$this->getMountedAction()->getNestingIndex())->getStatePath();

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$prefix.'.'.$field => $messages])->all());
        }
    }
}
