<?php

namespace App;

use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\DocumentApproval;
use App\Models\ProcurementRequest;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class DomainAttachments
{
    public const string DISK = 'domain-attachments';

    public const array OWNERS = [Asset::class, Contract::class, BudgetExpense::class, ProcurementRequest::class, DocumentApproval::class, SupportTicket::class, DeviceHandover::class];

    public static function ownerType(Model $owner): string
    {
        return match ($owner::class) {
            ProcurementRequest::class => 'procurement',
            DocumentApproval::class => 'document',
            SupportTicket::class => 'ticket',
            DeviceHandover::class => 'handover',
            Asset::class => 'asset',
            Contract::class => 'contract',
            BudgetExpense::class => 'budget-expense',
            default => abort(404),
        };
    }

    public static function resolveOwner(string $type, string $id): Model
    {
        $model = match ($type) {
            'procurement' => ProcurementRequest::class,
            'document' => DocumentApproval::class,
            'ticket' => SupportTicket::class,
            'handover' => DeviceHandover::class,
            'asset' => Asset::class,
            'contract' => Contract::class,
            'budget-expense' => BudgetExpense::class,
            default => abort(404),
        };

        return $model::findOrFail($id);
    }

    public static function findForRecord(Model $owner, int|string $mediaId): Media
    {
        abort_unless(in_array($owner::class, self::OWNERS, true) && $owner->exists, 404);
        Gate::authorize('view', $owner);

        return $owner->media()->where('collection_name', 'attachments')->findOrFail($mediaId);
    }

    public static function url(Model $owner, Media $media, bool $preview = false): string
    {
        return route($preview ? 'infravo.attachments.preview' : 'infravo.attachments.file', [
            'ownerType' => self::ownerType($owner), 'owner' => $owner->getKey(), 'media' => $media->getKey(),
        ]);
    }

    public static function previewType(Media $media): ?string
    {
        return match ($media->mime_type) {
            'application/pdf' => 'pdf',
            'image/png', 'image/jpeg' => 'image',
            default => null,
        };
    }

    public static function previewPath(Media $media): string
    {
        $path = self::path($media);
        abort_unless(self::previewType($media) !== null
            && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === $media->mime_type, 415);

        return $path;
    }

    public static function filename(Media $media): string
    {
        $name = basename(str_replace('\\', '/', (string) preg_replace('/[\x00-\x1F\x7F]/', '', $media->name)));

        return filled(trim($name)) ? $name : basename($media->file_name);
    }

    public static function upload(Model $owner, UploadedFile $file): Media
    {
        abort_unless(in_array($owner::class, self::OWNERS, true) && $owner->exists, 404);
        Gate::authorize('uploadAttachment', $owner);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        Validator::make(['file' => $file, 'mime' => $mime], [
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'extensions:pdf,png,jpg,jpeg', 'max:10240'],
            'mime' => [Rule::in(['application/pdf', 'image/png', 'image/jpeg'])],
        ], [
            'mime.in' => __('Allowed are PDF, PNG and JPEG.'),
            'file.mimes' => __('Allowed are PDF, PNG and JPEG.'), 'file.extensions' => __('Allowed are PDF, PNG and JPEG.'), 'file.max' => __('The file may be at most 10 MB.'),
        ])->validate();
        $extension = match ($mime) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', default => abort(422)
        };
        $media = $owner->addMedia($file)->usingFileName(Str::uuid().'.'.$extension)
            ->usingName(mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200))->toMediaCollection('attachments', self::DISK);
        activity($owner->getTable())->performedOn($owner)->causedBy(auth()->user())->event('attachment_added')
            ->withProperties(['file' => $media->name])->log('Attachment added');

        return $media;
    }

    public static function path(Media $media): string
    {
        abort_unless(in_array($media->model_type, self::OWNERS, true)
            && $media->collection_name === 'attachments' && $media->disk === self::DISK
            && in_array($media->conversions_disk, [null, '', self::DISK], true), 404);
        $root = realpath(Storage::disk(self::DISK)->path(''));
        $path = realpath($media->getPath());
        abort_unless($root !== false && $path !== false && is_file($path) && str_starts_with($path, $root.DIRECTORY_SEPARATOR), 404);

        return $path;
    }

    public static function remove(Model $owner, int $mediaId): void
    {
        Gate::authorize('deleteAttachment', $owner);
        $media = $owner->media()->where('collection_name', 'attachments')->findOrFail($mediaId);
        self::path($media);
        $name = $media->name;
        $media->delete();
        activity($owner->getTable())->performedOn($owner)->causedBy(auth()->user())->event('attachment_deleted')
            ->withProperties(['file' => $name])->log('Attachment deleted');
    }
}
