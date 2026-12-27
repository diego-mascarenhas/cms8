<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EnterpriseUsageRequest;
use App\Http\Requests\UpdateEnterpriseContactAccessRequest;
use App\Http\Requests\UpdateEnterpriseContactRoleRequest;
use App\Models\Contact;
use App\Models\ContactEnterprise;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantWhatsAppUsageByLineService;
use App\Services\Clients\ClientProfileBuilder;
use App\Services\Clients\ClientRoster;
use App\Services\Finance\StripeInvoicePdfRefresher;
use App\Services\InboxContactAccessService;
use App\Support\SearchNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EnterpriseController extends Controller
{
    /**
     * Display a listing of the user's team enterprises.
     */
    public function index(Request $request)
    {
        // Get the authenticated user
        $user = $request->user();

        if (! $user)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado',
            ], 401);
        }

        // Check if user has a current team
        if (! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no tiene equipo asignado',
            ], 400);
        }

        try
        {
            // Check if user can view any enterprises
            if (! $user->can('viewAny', Enterprise::class))
            {
                return response()->json([
                    'success' => false,
                    'error' => 'No tienes permisos para ver empresas',
                ], 403);
            }

            // Build base query with policy-based filtering
            $query = Enterprise::with(['status', 'type', 'responsible', 'enterpriseBillingAddresses']);

            // Apply role-based filtering using Policy
            $filterCallback = \App\Policies\ClientPolicy::getQueryFilter($user);
            $query = $filterCallback($query);

            $search = $request->get('search');
            if (is_string($search) && trim($search) !== '')
            {
                SearchNormalizer::applyColumnsNavbarConditions($query, ['name'], trim($search));
            }

            $query->orderBy('name');

            $enterprises = $query->paginate($request->get('per_page', 20));

            return response()->json([
                'success' => true,
                'data' => $enterprises,
                'team' => [
                    'id' => $user->currentTeam->id,
                    'name' => $user->currentTeam->name,
                ],
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->effectiveRoleName(),
                ],
                'access_level' => $user->hasRole('admin') ? 'full' : ($user->hasRole('collaborator') ? 'own_only' : 'permission_based'),
            ]);
        } catch (\Exception $e)
        {
            \Log::error('Error obteniendo empresas vía API', [
                'user_id' => $user->id,
                'team_id' => $user->currentTeam->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Error interno del servidor',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function roster(Request $request, ClientRoster $roster): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        if (! $user->can('viewAny', Enterprise::class))
        {
            return response()->json([
                'success' => false,
                'error' => 'No tienes permisos para ver clientes',
            ], 403);
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = min(50, max(1, (int) $request->get('per_page', 20)));
        $filter = (string) $request->get('filter', '');
        if (! in_array($filter, ['active', 'consumption', 'renewal'], true))
        {
            $filter = '';
        }

        $status = (string) $request->get('status', '');
        if (! in_array($status, ['1', '2', 'all'], true))
        {
            $status = '';
        }

        return response()->json([
            'success' => true,
            'data' => $roster->page(
                $user,
                $request->get('search'),
                $page,
                $perPage,
                $filter,
                $status,
                $request->get('type') === 'all',
                $request->boolean('brief'),
            ),
        ]);
    }

    /**
     * The enterprise the email is registered on, from the enterprises table.
     */
    public function registered(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        if (! $user->can('viewAny', Enterprise::class))
        {
            return response()->json([
                'success' => false,
                'error' => 'No tienes permisos para ver empresas',
            ], 403);
        }

        $email = mb_strtolower(trim((string) $request->validate([
            'email' => ['required', 'email'],
        ])['email']));

        $contact = Contact::query()
            ->where('team_id', $user->currentTeam->id)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->with('enterprises')
            ->first();

        if ($contact === null)
        {
            $accountId = User::query()->whereRaw('LOWER(email) = ?', [$email])->value('id');
            if (is_numeric($accountId))
            {
                $contact = Contact::query()
                    ->where('team_id', $user->currentTeam->id)
                    ->where('user_id', (int) $accountId)
                    ->with('enterprises')
                    ->first();
            }
        }

        $enterprise = $this->registeredEnterprise($contact);
        if ($enterprise === null || ! $user->can('view', $enterprise))
        {
            return response()->json([
                'success' => true,
                'data' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => (int) $enterprise->id,
                'name' => (string) $enterprise->name,
            ],
        ]);
    }

    private function registeredEnterprise(?Contact $contact): ?Enterprise
    {
        if ($contact === null)
        {
            return null;
        }

        $enterprises = $contact->enterprises;
        if ($contact->current_enterprise_id)
        {
            $current = $enterprises->firstWhere('id', (int) $contact->current_enterprise_id);
            if ($current instanceof Enterprise)
            {
                return $current;
            }
        }

        $first = $enterprises->first();

        return $first instanceof Enterprise ? $first : null;
    }

    /**
     * Client dossier used by the Axis client page.
     */
    public function profile(Request $request, string $id, ClientProfileBuilder $profiles)
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->where('id', $id)->first();

        if (! $enterprise || ! $user->can('view', $enterprise))
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $profiles->build($enterprise),
            'roles' => ContactEnterprise::ROLES,
        ]);
    }

    /**
     * A fresh Stripe PDF URL. The stored one expires, so the portal asks again on each click.
     */
    public function invoicePdf(Request $request, string $id, string $invoiceId, StripeInvoicePdfRefresher $pdfs): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->where('id', $id)->first();

        if (! $enterprise || ! $user->can('view', $enterprise))
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        }

        $invoice = Invoice::query()
            ->where('team_id', $enterprise->team_id)
            ->where('enterprise_id', $enterprise->id)
            ->whereKey($invoiceId)
            ->first();

        if (! $invoice instanceof Invoice)
        {
            return response()->json([
                'success' => false,
                'error' => 'Factura no encontrada',
            ], 404);
        }

        $url = $pdfs->freshPdfUrl($invoice) ?: $invoice->stripeInvoicePdfUrl();
        if (! is_string($url) || ! str_starts_with($url, 'https://'))
        {
            return response()->json([
                'success' => false,
                'error' => 'El PDF no está disponible',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => ['url' => $url],
        ]);
    }

    /**
     * Live period usage for the SaaS team linked to this client's Stripe customer.
     */
    public function usage(EnterpriseUsageRequest $request, string $id, AssistantWhatsAppUsageByLineService $usage): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'message' => __('Usuario no autenticado o sin equipo'),
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->whereKey($id)->first();

        if (! $enterprise || ! $user->can('view', $enterprise))
        {
            return response()->json([
                'success' => false,
                'message' => __('Empresa no encontrada'),
            ], 404);
        }

        $customerId = trim((string) ($enterprise->code ?? ''));

        if ($customerId === '')
        {
            return response()->json([
                'success' => false,
                'message' => __('Este cliente no tiene cliente Stripe vinculado.'),
                'linked' => false,
            ], 404);
        }

        $customerTeam = Team::findByStripeCustomerId($customerId);

        if (! $customerTeam)
        {
            return response()->json([
                'success' => false,
                'message' => __('Este cliente no tiene equipo de plataforma vinculado.'),
                'linked' => false,
            ], 404);
        }

        $from = $request->filled('from') ? $request->date('from') : null;
        $to = $request->filled('to') ? $request->date('to') : null;

        return response()->json([
            'success' => true,
            'linked' => true,
            'team_id' => (int) $customerTeam->id,
            'data' => $usage->forTeam($customerTeam, $from, $to),
        ]);
    }

    /**
     * Set or resend portal access for a contact of this company.
     */
    public function updateContactAccess(
        UpdateEnterpriseContactAccessRequest $request,
        string $id,
        string $contactId,
        InboxContactAccessService $access,
    ): JsonResponse {
        $user = $request->user();

        if (! $user?->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->whereKey($id)->first();

        if (! $enterprise || $enterprise->team_id !== $user->currentTeam->id || ! $user->can('update', $enterprise))
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        }

        $contact = Contact::query()->whereKey($contactId)->first();

        if (! $contact || ! $contact->enterprises()->where('enterprises.id', $enterprise->id)->exists())
        {
            return response()->json([
                'success' => false,
                'error' => 'Contacto no encontrado',
            ], 404);
        }

        $password = trim((string) ($request->validated('password') ?? ''));
        $sendAccess = (bool) ($request->validated('send_access') ?? false);

        try
        {
            $result = $access->apply(
                $user->currentTeam,
                $contact->fresh(),
                $password !== '' ? $password : null,
                $sendAccess,
            );
        } catch (HttpException $exception)
        {
            return response()->json([
                'success' => false,
                'error' => $exception->getMessage(),
            ], $exception->getStatusCode());
        }

        return response()->json([
            'success' => true,
            'access' => $result,
        ]);
    }

    /**
     * Change a contact's role inside this company.
     */
    public function updateContactRole(UpdateEnterpriseContactRoleRequest $request, string $id, string $contactId): JsonResponse
    {
        $user = $request->user();

        if (! $user?->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->whereKey($id)->first();

        if (! $enterprise || $enterprise->team_id !== $user->currentTeam->id || ! $user->can('update', $enterprise))
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        }

        $contact = Contact::query()->whereKey($contactId)->first();

        if (! $contact || ! $contact->enterprises()->where('enterprises.id', $enterprise->id)->exists())
        {
            return response()->json([
                'success' => false,
                'error' => 'Contacto no encontrado',
            ], 404);
        }

        $role = $request->validated('role');
        $contact->enterprises()->updateExistingPivot($enterprise->id, [
            'position' => $role,
        ]);

        return response()->json([
            'success' => true,
            'role' => $role,
        ]);
    }

    /**
     * Remove the contact from this company. The contact and its login stay.
     */
    public function detachContact(Request $request, string $id, string $contactId): JsonResponse
    {
        $user = $request->user();

        if (! $user?->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        $enterprise = Enterprise::withTrashed()->whereKey($id)->first();

        if (! $enterprise || $enterprise->team_id !== $user->currentTeam->id || ! $user->can('update', $enterprise))
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        }

        $contact = Contact::query()->whereKey($contactId)->first();

        if (! $contact || ! $contact->enterprises()->where('enterprises.id', $enterprise->id)->exists())
        {
            return response()->json([
                'success' => false,
                'error' => 'Contacto no encontrado',
            ], 404);
        }

        $contact->enterprises()->detach($enterprise->id);
        $contact->unsetRelation('enterprises');

        if ((int) $contact->current_enterprise_id === (int) $enterprise->id)
        {
            $nextEnterprise = $contact->enterprises()->orderBy('enterprises.id')->first();
            $contact->update([
                'current_enterprise_id' => $nextEnterprise?->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Contacto desvinculado correctamente.',
        ]);
    }

    /**
     * Display the specified enterprise.
     */
    public function show(Request $request, string $id)
    {
        $user = $request->user();

        if (! $user || ! $user->currentTeam)
        {
            return response()->json([
                'success' => false,
                'error' => 'Usuario no autenticado o sin equipo',
            ], 401);
        }

        try
        {
            // Find the enterprise first
            $enterprise = Enterprise::where('id', $id)
                ->with(['status', 'type', 'responsible', 'enterpriseBillingAddresses', 'contacts'])
                ->firstOrFail();

            // Check if user can view this specific enterprise
            if (! $user->can('view', $enterprise))
            {
                return response()->json([
                    'success' => false,
                    'error' => 'No tienes permisos para ver esta empresa',
                ], 403);
            }

            return response()->json([
                'success' => true,
                'data' => $enterprise,
                'access_level' => $user->hasRole('admin') ? 'full' : ($user->hasRole('collaborator') ? 'own_only' : 'permission_based'),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e)
        {
            return response()->json([
                'success' => false,
                'error' => 'Empresa no encontrada',
            ], 404);
        } catch (\Exception $e)
        {
            \Log::error('Error obteniendo empresa vía API', [
                'user_id' => $user->id,
                'team_id' => $user->currentTeam->id,
                'enterprise_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Error interno del servidor',
            ], 500);
        }
    }
}
