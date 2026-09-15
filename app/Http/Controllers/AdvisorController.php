<?php

namespace App\Http\Controllers;

use App\Advisor\AdvisorService;
use App\Advisor\AuctionConflictException;
use App\Advisor\InvalidLeagueCalendarException;
use App\Advisor\LeagueCalendar;
use App\Advisor\ProfileRequestException;
use App\Advisor\RosterValidationError;
use App\Advisor\SosFanta\SosFantaException;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdvisorController extends Controller
{
    public function defaultProfile(): JsonResponse
    {
        try {
            return response()->json($this->advisor()->defaultProfile()->toClientArray());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'default_profile_unavailable', 'The default profile is unavailable.');
        }
    }

    public function profiles(): JsonResponse
    {
        try {
            return response()->json(['profiles' => $this->advisor()->profileIndex()]);
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'Profile storage is unavailable.');
        }
    }

    public function showProfile(string $name): JsonResponse
    {
        try {
            return response()->json($this->advisor()->loadSavedProfile($name)->toClientArray());
        } catch (ProfileRequestException $error) {
            if (str_contains($error->getMessage(), 'does not exist')) {
                return $this->error(Response::HTTP_NOT_FOUND, 'profile_not_found', 'The profile does not exist.');
            }

            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        } catch (\InvalidArgumentException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile_name', $error->getMessage());
        } catch (\Throwable $error) {
            return $this->error(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_source_data', $error->getMessage());
        }
    }

    public function saveProfile(Request $request, string $name): JsonResponse
    {
        $value = $request->all();
        try {
            $profile = $this->advisor()->saveProfile($name, $value, $this->actor($request));
        } catch (ProfileRequestException|\InvalidArgumentException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'The profile could not be saved.');
        }

        return response()->json($profile->toClientArray());
    }

    public function generate(Request $request): JsonResponse
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');
        try {
            $profile = $this->advisor()->resolveProfile($request->all());
            $result = $this->advisor()->generate($profile, $this->actor($request));
        } catch (ProfileRequestException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        } catch (\Throwable $error) {
            report($error);

            return $this->error(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'invalid_source_data',
                $this->publicErrorMessage($error, 'Generazione non riuscita.'),
            );
        }

        return response()->json($result);
    }

    public function simulate(Request $request): JsonResponse
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');
        try {
            $profile = $this->advisor()->resolveProfile($request->all());
        } catch (ProfileRequestException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        } catch (\Throwable $error) {
            report($error);

            return $this->error(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'invalid_source_data',
                $this->publicErrorMessage($error, 'Simulazione non riuscita.'),
            );
        }
        $iterations = $request->integer('iterations', 1000);
        $seed = $request->integer('seed', 202627);
        if ($iterations < 100 || $iterations > 50000) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_iterations', 'Iterations must be an integer between 100 and 50000.');
        }
        $rosterMode = $request->input('roster_mode', 'sample');
        if (! in_array($rosterMode, ['sample', 'auction'], true)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_roster_mode', "roster_mode must be 'sample' or 'auction'.");
        }
        $rosters = $request->input('rosters');
        if ($rosterMode === 'auction') {
            if (! is_array($rosters)) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_rosters', 'Auction simulation requires a roster object.');
            }
            foreach ($rosters as $team => $roster) {
                if (! is_string($team) || ! is_array($roster) || array_filter($roster, fn ($id) => ! is_int($id))) {
                    return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_rosters', 'Rosters must map team names to arrays of integer player IDs.');
                }
            }
        } elseif ($request->exists('rosters')) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_rosters', 'Sample simulation does not accept custom rosters.');
        }
        try {
            return response()->json($this->advisor()->simulate(
                $profile,
                $iterations,
                $seed,
                $this->actor($request),
                $rosterMode,
                $rosterMode === 'auction' ? $rosters : null,
            ));
        } catch (RosterValidationError $error) {
            return $this->error(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_rosters', $error->getMessage());
        } catch (\Throwable $error) {
            report($error);

            return $this->error(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'invalid_source_data',
                $this->publicErrorMessage($error, 'Simulazione non riuscita.'),
            );
        }
    }

    public function leagueCalendarTemplate(): Response
    {
        return response(LeagueCalendar::buildLegacyCalendarTemplate(), Response::HTTP_OK, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="calendario_lega_template.xlsx"',
        ]);
    }

    public function sourceStatus(Request $request): JsonResponse
    {
        try {
            return response()->json(['sources' => $this->advisor()->sourceStatus($request->all())]);
        } catch (ProfileRequestException|\InvalidArgumentException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        }
    }

    public function upload(Request $request, string $profile, string $group, string $name): JsonResponse
    {
        if (! in_array($group, AdvisorService::SOURCE_GROUPS, true) || ! isset(AdvisorService::SOURCE_SUFFIXES[$group][$name])) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_upload_path', 'Upload paths must identify a profile, source group, and source name.');
        }
        $filename = (string) $request->header('X-Filename', '');
        $expected = AdvisorService::SOURCE_SUFFIXES[$group][$name];
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== ltrim($expected, '.')) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_upload_type', "This source requires a {$expected} file.");
        }
        try {
            $result = $this->advisor()->storeUpload($profile, $group, $name, $filename, $request->getContent(), $this->actor($request));
        } catch (InvalidLeagueCalendarException $error) {
            return $this->error(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_league_calendar', $error->getMessage());
        } catch (\InvalidArgumentException $error) {
            $code = str_contains($error->getMessage(), 'size') ? 'invalid_upload_size' : 'invalid_upload_path';
            $status = $code === 'invalid_upload_size' ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE : Response::HTTP_BAD_REQUEST;

            return $this->error($status, $code, $error->getMessage());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'upload_failed', 'The source file could not be stored.');
        }

        return response()->json($result);
    }

    public function manifest(): JsonResponse
    {
        try {
            return response()->json($this->advisor()->datasetManifest());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'Dataset storage is unavailable.');
        }
    }

    public function dataset(string $profile, string $season, string $file): JsonResponse
    {
        $path = $profile.'/'.$season.'/'.$file;
        try {
            $fullPath = $this->advisor()->datasetPath($path);
        } catch (\InvalidArgumentException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_dataset_path', $error->getMessage());
        }
        if (! is_file($fullPath)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'dataset_not_found', 'The dataset does not exist.');
        }
        try {
            $value = json_decode((string) file_get_contents($fullPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'The dataset is invalid or unreadable.');
        }

        return response()->json($value);
    }

    public function showAuction(string $profile): JsonResponse
    {
        try {
            return response()->json($this->advisor()->auctionState($profile));
        } catch (\InvalidArgumentException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile_name', $error->getMessage());
        }
    }

    public function saveAuction(Request $request, string $profile): JsonResponse
    {
        $state = $request->input('state');
        if (! is_array($state)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_auction_state', 'Auction state is required.');
        }
        $revision = $request->input('revision');
        $expectedRevision = is_numeric($revision) ? (int) $revision : null;
        try {
            return response()->json($this->advisor()->saveAuctionState(
                $profile,
                $state,
                $this->actor($request),
                $expectedRevision,
            ));
        } catch (AuctionConflictException $error) {
            return $this->conflict($error);
        } catch (\InvalidArgumentException $error) {
            $code = str_contains($error->getMessage(), 'Profile names') ? 'invalid_profile_name' : 'invalid_auction_state';

            return $this->error(Response::HTTP_BAD_REQUEST, $code, $error->getMessage());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'The auction could not be saved.');
        }
    }

    public function applyAuction(Request $request, string $profile): JsonResponse
    {
        try {
            return response()->json($this->advisor()->applyAuctionEvent(
                $profile,
                $request->only(['type', 'playerId', 'player_id', 'owner', 'price', 'player_name', 'identity']),
                $this->actor($request),
            ));
        } catch (AuctionConflictException $error) {
            return $this->conflict($error);
        } catch (\InvalidArgumentException $error) {
            $code = str_contains($error->getMessage(), 'Profile names') ? 'invalid_profile_name' : 'invalid_auction_event';

            return $this->error(Response::HTTP_BAD_REQUEST, $code, $error->getMessage());
        } catch (\Throwable) {
            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', 'The auction event could not be applied.');
        }
    }

    public function checkFormationUpdates(Request $request): JsonResponse
    {
        set_time_limit(60);

        return $this->formationUpdateResponse(function () use ($request) {
            return $this->advisor()->checkFormationUpdates($this->advisor()->resolveProfile($request->all()));
        }, 'update_check_failed', 'Il controllo delle formazioni SOS Fanta non è riuscito.');
    }

    public function formationUpdateStatus(Request $request): JsonResponse
    {
        return $this->formationUpdateResponse(function () use ($request) {
            return $this->advisor()->formationUpdateStatus($this->advisor()->resolveProfile($request->all()));
        }, 'snapshot_unavailable', 'Lo snapshot delle formazioni non è disponibile.');
    }

    public function acceptFormationUpdates(Request $request): JsonResponse
    {
        $contentHash = $request->input('content_hash', '');
        if (! is_string($contentHash)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_snapshot_hash', 'Lo hash dello snapshot deve essere una stringa.');
        }

        return $this->formationUpdateResponse(function () use ($request, $contentHash) {
            return $this->advisor()->acceptFormationUpdates($this->advisor()->resolveProfile($request->all()), $contentHash);
        }, 'snapshot_unavailable', 'Lo snapshot delle formazioni non è disponibile.');
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     */
    private function formationUpdateResponse(callable $callback, string $code, string $fallback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (ProfileRequestException $error) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_profile', $error->getMessage());
        } catch (SosFantaException $error) {
            $status = str_contains($error->getMessage(), 'raggiungibile') || str_contains($error->getMessage(), 'HTTP')
                ? Response::HTTP_BAD_GATEWAY
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->error($status, $code, $error->getMessage() !== '' ? $error->getMessage() : $fallback);
        } catch (\Throwable $error) {
            report($error);

            return $this->error(Response::HTTP_INTERNAL_SERVER_ERROR, 'storage_error', $fallback);
        }
    }

    public function activity(): JsonResponse
    {
        return response()->json(['activities' => $this->advisor()->recentActivity()]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $workspace = $request->attributes->get('workspace');

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_host' => (bool) $user->is_host,
            'workspace' => $workspace ? [
                'id' => $workspace->id,
                'name' => $workspace->name,
            ] : null,
        ]);
    }

    private function advisor(): AdvisorService
    {
        $workspace = request()->attributes->get('workspace');
        if (! $workspace instanceof Workspace) {
            throw new \RuntimeException('A workspace is required.');
        }

        return AdvisorService::forWorkspace($workspace);
    }

    private function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    private function publicErrorMessage(\Throwable $error, string $fallback): string
    {
        $message = trim($error->getMessage());

        return $message !== '' ? $message : $fallback;
    }

    private function conflict(AuctionConflictException $error): JsonResponse
    {
        return $this->error(Response::HTTP_CONFLICT, 'auction_conflict', $error->getMessage(), $error->snapshot);
    }

    private function error(int $status, string $code, string $message, mixed $details = null): JsonResponse
    {
        $payload = ['code' => $code, 'message' => $message];
        if ($details !== null) {
            $payload['details'] = $details;
        }

        return response()->json(['error' => $payload], $status);
    }
}
