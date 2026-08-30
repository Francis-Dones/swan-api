<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreModuleSettingRequest;
use App\Http\Requests\VesselNameQueryRequest;
use App\Models\ModuleSetting;
use App\Support\VesselScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Per-vessel mobile module on/off switches.
 *
 * Modules: viq (VIQ questionnaire), vessel_photos (Vessel Photos), drill
 * (SIRE Readiness Drill). A vessel with no module_settings row is enabled
 * for every module by default -- absence never means "off". Only a
 * developer account (role='developer') may list or toggle module state --
 * a shore ('admin') account is refused, same as crew; crew may only read
 * their own vessel's flags via GET /module-settings.
 */
class ModuleSettingController extends Controller
{
    /**
     * GET /api/module-settings?vessel_name=X
     *
     * The flags map the mobile app reads to decide which modules to show.
     * Crew are pinned to their own vessel by VesselNameQueryRequest (403 if
     * they have none); shore must name the vessel explicitly.
     */
    public function index(VesselNameQueryRequest $request): JsonResponse
    {
        try {
            $data = $this->flagsFor($request->vesselName());
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve module settings');
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * GET /api/module-settings/all (developer only)
     *
     * One row per vessel with all three flags, for the portal's control
     * panel. The vessel list is the union of every vessel the system knows
     * about (module_settings, tb_exam, inspection_images, users), so a
     * vessel with no settings row still appears -- all true. Optional
     * ?vessel_name= narrows to an exact match.
     */
    public function all(Request $request): JsonResponse
    {
        if (! VesselScope::isDeveloper($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'This action is unauthorized.',
            ], 403);
        }

        $filter = trim((string) $request->input('vessel_name', ''));

        try {
            $vessels = $this->knownVessels($filter);

            $rowsByVessel = ModuleSetting::query()
                ->when($filter !== '', fn ($q) => $q->where('vessel_name', $filter))
                ->get()
                ->groupBy('vessel_name');

            $data = $vessels->map(function (string $vessel) use ($rowsByVessel) {
                $flags = $this->flagsFromRows($rowsByVessel->get($vessel, collect()));

                return array_merge(['vessel_name' => $vessel], $flags);
            })->values()->all();
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve module settings');
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * POST /api/module-settings (developer only, via StoreModuleSettingRequest)
     *
     * Upserts one module's flag for one vessel and returns the vessel's full
     * updated flags map, in the same shape as GET /module-settings.
     */
    public function store(StoreModuleSettingRequest $request): JsonResponse
    {
        try {
            DB::transaction(function () use ($request) {
                ModuleSetting::query()->updateOrCreate(
                    ['vessel_name' => $request->vesselName(), 'module' => $request->module()],
                    ['is_enabled' => $request->isEnabled(), 'updated_by' => $request->updatedBy()]
                );
            });

            $data = $this->flagsFor($request->vesselName());
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to update module setting');
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * @return array{viq: bool, vessel_photos: bool, drill: bool, vessel_name: string}
     */
    private function flagsFor(string $vessel): array
    {
        $rows = ModuleSetting::query()->where('vessel_name', $vessel)->get();

        return array_merge($this->flagsFromRows($rows), ['vessel_name' => $vessel]);
    }

    /**
     * All three modules defaulted to true, overridden by whichever of the
     * given rows have an explicit setting.
     *
     * @param  Collection<int, ModuleSetting>  $rows
     * @return array{viq: bool, vessel_photos: bool, drill: bool}
     */
    private function flagsFromRows(Collection $rows): array
    {
        $byModule = $rows->keyBy('module');

        $flags = [];

        foreach (ModuleSetting::MODULES as $module) {
            $row = $byModule->get($module);
            $flags[$module] = $row ? (bool) $row->is_enabled : true;
        }

        return $flags;
    }

    /**
     * Distinct vessel names the system knows about: the union of
     * module_settings, tb_exam, inspection_images and users vessel_name
     * columns, so a vessel with no settings row still shows up in the
     * control panel (all true). An optional exact filter narrows the set
     * rather than adding to it -- an unknown vessel_name yields an empty
     * list.
     *
     * @return Collection<int, string>
     */
    private function knownVessels(string $filter): Collection
    {
        $union = DB::table('module_settings')->select('vessel_name')
            ->unionAll(DB::table('tb_exam')->select('vessel_name'))
            ->unionAll(DB::table('inspection_images')->select('vessel_name'))
            ->unionAll(DB::table('users')->select('vessel_name'));

        $query = DB::query()->fromSub($union, 'v')
            ->whereNotNull('vessel_name')
            ->where('vessel_name', '!=', '')
            ->distinct();

        if ($filter !== '') {
            $query->where('vessel_name', $filter);
        }

        return $query->orderBy('vessel_name')->pluck('vessel_name');
    }

    private function failed(\Throwable $e, string $message): JsonResponse
    {
        Log::error($message, ['exception' => $e]);

        return response()->json([
            'success' => false,
            'message' => $message,
        ], 500);
    }
}
