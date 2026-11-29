<?php

namespace App\Filament\Pages\Auth;

use App\Locales;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

/** Profile page of both panels with the user's interface language in addition to Filament's fields. */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                Select::make('locale')->label(__('Language'))->options(Locales::SUPPORTED)->in(array_keys(Locales::SUPPORTED))
                    ->placeholder(fn (): string => __('Default (:language)', ['language' => Locales::SUPPORTED[Locales::default()]]))
                    ->helperText(__('Applies to the interface and to e-mails you receive.')),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }

    /** A new language applies at once: the confirmation uses it and the page reloads in it. */
    protected function afterSave(): void
    {
        if ($this->getUser()->wasChanged('locale')) {
            Locales::use(Locales::for($this->getUser()));
            $this->redirect(static::getUrl());
        }
    }
}
