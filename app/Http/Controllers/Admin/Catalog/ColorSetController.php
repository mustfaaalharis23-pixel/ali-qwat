<?php

namespace App\Http\Controllers\Admin\Catalog;

use App\Http\Controllers\Admin\Concerns\ListsRecords;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ColorSetResource;
use App\Models\Color;
use App\Models\ColorSet;
use App\Models\Item;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The ready color sets of a packet: a unique name and the pieces of each color in one packet, which fill a whole packet (20 or 24).
 * A purchase line reads the sets of its packet from options() and copies the chosen one's colors.
 */
class ColorSetController extends Controller
{
    use ListsRecords;

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ColorSet::class);

        $sets = $this->listRecords(
            ColorSet::query()->with('colors:id,name'),
            $request,
            searchable: ['name'],
            sortable: ['id' => 'id', 'name' => 'name', 'pieces' => 'pieces'],
            defaultSort: ['column' => 'name', 'direction' => 'asc'],
        );

        return ColorSetResource::collection($sets)->additional([
            'can' => ['create' => Gate::allows('create', ColorSet::class), 'create_colors' => Gate::allows('create', Color::class)],
        ]);
    }

    public function store(Request $request): ColorSetResource
    {
        Gate::authorize('create', ColorSet::class);

        return new ColorSetResource($this->save($request, new ColorSet));
    }

    public function update(Request $request, ColorSet $colorSet): ColorSetResource
    {
        Gate::authorize('update', $colorSet);

        return new ColorSetResource($this->save($request, $colorSet));
    }

    public function destroy(ColorSet $colorSet): JsonResponse
    {
        Gate::authorize('delete', $colorSet);

        $colorSet->delete();

        return response()->json(status: 204);
    }

    public function restore(int $colorSet): ColorSetResource
    {
        $record = ColorSet::onlyTrashed()->findOrFail($colorSet);
        Gate::authorize('restore', $record);

        $record->restore();

        return new ColorSetResource($record->load('colors:id,name'));
    }

    public function forceDelete(int $colorSet): JsonResponse
    {
        $record = ColorSet::withTrashed()->findOrFail($colorSet);
        Gate::authorize('forceDelete', $record);

        $record->forceDelete();

        return response()->json(status: 204);
    }

    /**
     * The sets that fill a packet of these pieces, for the purchase line's picker, each with its colors to copy into the line;
     * every set when no pieces are given, for the set a sets-entered invoice adds its next items in. Only names are shown, so any signed-in user may read them, like the other choices of the purchase form.
     */
    public function options(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'pieces' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $sets = ColorSet::query()
            ->with('colors:id,name')
            ->when(filled($filters['pieces'] ?? null), fn ($query) => $query->where('pieces', (int) $filters['pieces']))
            ->when(filled($filters['search'] ?? null), fn ($query) => $query->whereLike('name', '%'.$filters['search'].'%', caseSensitive: false))
            ->orderBy('name')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $sets->map(fn (ColorSet $set): array => [
                'value' => $set->id,
                'label' => $set->name,
                'description' => ColorSetResource::describe($set),
                'colors' => ColorSetResource::colorsOf($set),
            ])->values(),
        ]);
    }

    /**
     * Saves the set with its colors in the order they were sent; its pieces are the sum of its colors' pieces.
     */
    private function save(Request $request, ColorSet $colorSet): ColorSet
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique(ColorSet::class, 'name')->ignore($colorSet)],
            'colors' => ['required', 'array', 'list', $this->fillsAPacket()],
            'colors.*.color_id' => ['required', 'integer', 'distinct', Rule::exists(Color::class, 'id')->withoutTrashed()],
            'colors.*.pieces' => ['required', 'integer', 'gt:0'],
        ], attributes: [
            'name' => __('filament/resources/color_set.fields.name'),
            'colors' => __('filament/resources/color_set.fields.colors'),
            'colors.*.color_id' => __('filament/resources/color.fields.name'),
            'colors.*.pieces' => __('filament/resources/color_set.fields.pieces'),
        ]);

        return DB::transaction(function () use ($colorSet, $data): ColorSet {
            $colorSet->fill(['name' => $data['name'], 'pieces' => array_sum(array_column($data['colors'], 'pieces'))])->save();
            $colorSet->colors()->sync(collect($data['colors'])->mapWithKeys(fn (array $color): array => [(int) $color['color_id'] => ['pieces' => (int) $color['pieces']]])->all());

            return $colorSet->load('colors:id,name');
        });
    }

    /**
     * The pieces of the colors make one whole packet of an item: 20 or 24.
     */
    private function fillsAPacket(): Closure
    {
        return function (string $attribute, mixed $colors, Closure $fail): void {
            $pieces = collect((array) $colors)->sum(fn (mixed $color): int => is_array($color) ? (int) ($color['pieces'] ?? 0) : 0);

            if (! in_array($pieces, Item::PACKET_SIZES, true)) {
                $fail(__('filament/resources/color_set.validation.must_fill_a_packet', ['pieces' => $pieces, 'sizes' => implode(' / ', Item::PACKET_SIZES)]));
            }
        };
    }
}
