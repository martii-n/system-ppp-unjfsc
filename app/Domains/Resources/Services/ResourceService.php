<?php

namespace App\Domains\Resources\Services;

use App\Domains\Academic\Models\Faculty;
use App\Domains\Academic\Models\School;
use App\Domains\Academic\Models\Section;
use App\Domains\Company\Models\Company;
use App\Domains\Documents\Services\DocumentService;
use App\Domains\Identity\Models\Assignment;
use App\Domains\Identity\Models\Person;
use App\Domains\Identity\Models\User;
use App\Domains\Resources\Models\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

class ResourceService
{
    protected $documentService;

    public function __construct(DocumentService $documentService)
    {
        $this->documentService = $documentService;
    }

    /**
     * Store a resource.
     */
    public function storeResource(array $data, Model $uploader): Resource
    {
        return DB::transaction(function () use ($data, $uploader) {
            $resource = Resource::query()->create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'uploader_id' => $uploader->id,
                'uploader_type' => $uploader->getMorphClass(),
                'role_id' => $data['role_id'],
                'level' => $data['level'],
                'document_type_id' => $data['document_type_id'],
                'location_id' => $data['location_id'] ?? null,
                'location_type' => $data['location_type'] ?? null,
                'semester_id' => $data['semester_id'] ?? null,
            ]);

            $this->documentService->registerDocument([
                'name' => $data['name'],
                'file' => $data['file'],
                'document_type_id' => $data['document_type_id'],
                'context' => 'resource',
            ], $uploader, $resource);

            $resource->load('documents')->documents->each->append('file_url');

            return $resource;
        });
    }

    /**
     * List resources for a user based on role, semester, and locations.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function listResourcesForUser(int $roleId, ?int $semesterId, array $locations = [])
    {
        $query = Resource::query()->where(function ($q) use ($roleId) {
            $q->where('role_id', $roleId)->orWhereNull('role_id');
        })
            ->where('status', 1)
            ->where(function ($q) use ($semesterId) {
                $q->where('semester_id', $semesterId)->orWhereNull('semester_id');
            });

        $query->where(function ($q) use ($locations) {
            $q->where('level', 1);

            foreach ($locations as $loc) {
                if (! isset($loc['type']) || ! isset($loc['id'])) {
                    continue;
                }

                $q->orWhere(function ($q) use ($loc) {
                    $q->where('location_type', $loc['type'])
                        ->where('location_id', $loc['id']);
                });
            }
        });

        // Los archivos son privados: el frontend los abre con una URL firmada (file_url).
        return $query->with('documents')->get()
            ->each(fn ($resource) => $resource->documents->each->append('file_url'));
    }

    /**
     * Listado completo para el administrador: incluye los recursos publicados
     * por cualquier rol y muestra quién los subió.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function listAllResources(?int $semesterId = null)
    {
        return Resource::query()
            ->where('status', 1)
            ->when($semesterId, fn ($query) => $query->where(function ($query) use ($semesterId) {
                $query->where('semester_id', $semesterId)->orWhereNull('semester_id');
            }))
            ->with([
                'documents',
                'role',
                'documentType',
                'location',
                'uploader' => function (MorphTo $morphTo) {
                    $morphTo->morphWith([
                        Assignment::class => ['user.person'],
                    ]);
                },
            ])
            ->latest('id')
            ->get()
            // Los archivos son privados: el frontend los abre con una URL firmada (file_url).
            ->each(fn (Resource $resource) => $resource->documents->each->append('file_url'))
            ->map(fn (Resource $resource) => $this->adminResourcePayload($resource));
    }

    /**
     * @return array<string, mixed>
     */
    private function adminResourcePayload(Resource $resource): array
    {
        [$uploaderName, $uploaderKind] = $this->uploaderMeta($resource->uploader);

        return [
            ...$resource->toArray(),
            'uploader_name' => $uploaderName,
            'uploader_kind' => $uploaderKind,
            'target_role_name' => $resource->role?->name,
            'document_type_name' => $resource->documentType?->name,
            'location_name' => $resource->location?->name,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function uploaderMeta(?Model $uploader): array
    {
        if ($uploader instanceof Assignment) {
            $person = $uploader->user?->person;
            $name = trim(($person?->names ?? '').' '.($person?->surnames ?? ''))
                ?: ($uploader->user?->name ?? 'Usuario');

            return [
                $name,
                match ((int) $uploader->role_id) {
                    1 => 'Administración',
                    2 => 'Subadministración',
                    3, 4 => 'Docente',
                    5 => 'Estudiante',
                    default => 'Usuario',
                },
            ];
        }

        if ($uploader instanceof User) {
            $person = $uploader->person;
            $name = trim(($person?->names ?? '').' '.($person?->surnames ?? ''))
                ?: $uploader->name;

            return [$name ?: 'Administración', 'Administración'];
        }

        if ($uploader instanceof Person) {
            return [
                trim(($uploader->names ?? '').' '.($uploader->surnames ?? '')) ?: 'Empresa',
                'Empresa',
            ];
        }

        if ($uploader instanceof Company) {
            return [$uploader->name, 'Empresa'];
        }

        return ['Sistema', 'Sistema'];
    }

    public function registerResourceAcademic(Model $uploader, array $data): void
    {
        DB::transaction(function () use ($uploader, $data) {
            $levelModels = [
                2 => (new Faculty)->getMorphClass(),
                3 => (new School)->getMorphClass(),
                4 => (new Section)->getMorphClass(),
                5 => (new Company)->getMorphClass(),
            ];
            $data['location_type'] = $levelModels[$data['level']] ?? null;

            // Si role_id es null, es un recurso público de sistema
            if (is_null($data['role_id'])) {
                $data['level'] = 1; // Forzamos Global
                $data['location_id'] = null;
                $data['location_type'] = null;
            }

            $this->storeResource($data, $uploader);
        });
    }

    /**
     * Update a resource and optionally its document.
     */
    public function updateResource(Resource $resource, array $data, Model $uploader): Resource
    {
        return DB::transaction(function () use ($resource, $data, $uploader) {
            $resource->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
            ]);

            if (isset($data['file'])) {
                // Eliminar el documento anterior si existe
                foreach ($resource->documents as $document) {
                    $this->documentService->removerDocument($document);
                }

                // Registrar el nuevo documento
                $this->documentService->registerDocument([
                    'name' => $data['name'],
                    'file' => $data['file'],
                    'document_type_id' => $resource->document_type_id,
                    'context' => 'resource',
                ], $uploader, $resource);
            }

            $resource->load('documents')->documents->each->append('file_url');

            return $resource;
        });
    }

    /**
     * Delete a resource and its associated documents.
     */
    public function deleteResource(Resource $resource): void
    {
        DB::transaction(function () use ($resource) {
            // Eliminar documentos asociados (físico y base de datos)
            foreach ($resource->documents as $document) {
                $this->documentService->removerDocument($document);
            }

            // Eliminar el recurso
            $resource->delete();
        });
    }
}
