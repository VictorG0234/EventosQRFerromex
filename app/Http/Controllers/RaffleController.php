<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Prize;
use App\Models\Guest;
use App\Models\RaffleEntry;
use App\Models\RaffleLog;
use App\Services\RaffleService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Exception;
use Carbon\Carbon;

class RaffleController extends Controller
{
    protected $raffleService;

    public function __construct(RaffleService $raffleService)
    {
        $this->raffleService = $raffleService;
    }

    /**
     * Display the main raffle interface.
     */
    public function index(Event $event)
    {
        $this->authorize('view', $event);

        // Optimización: Pre-cargar todos los datos necesarios en una sola consulta
        $prizes = $event->prizes()
            ->where('active', true)
            ->where('name', '!=', 'Rifa General') // Excluir el premio especial
            ->withCount([
                'raffleEntries',
                'raffleEntries as winners_count' => function ($query) {
                    $query->where('status', 'won');
                }
            ])
            ->get();

        // Pre-calcular estadísticas de participantes únicos por premio
        $uniqueParticipantsByPrize = DB::table('raffle_entries')
            ->whereIn('prize_id', $prizes->pluck('id'))
            ->select('prize_id', DB::raw('COUNT(DISTINCT guest_id) as count'))
            ->groupBy('prize_id')
            ->pluck('count', 'prize_id');

        // Pre-calcular todos los guests elegibles para rifa general una sola vez
        // Obtener todos los guests elegibles del evento (sin filtrar por premio específico)
        $allEligibleGuestsQuery = \App\Models\Guest::where('event_id', $event->id)
            ->whereHas('attendance')
            ->whereDoesntHave('raffleEntries', function ($q) use ($event) {
                $q->where('event_id', $event->id)
                  ->where('status', 'won')
                  ->whereHas('prize', function ($pq) {
                      $pq->where('name', '!=', 'Rifa General');
                  });
            })
            ->where(function ($q) {
                $q->whereRaw('TRIM(LOWER(descripcion)) = ?', ['general'])
                  ->orWhereRaw('TRIM(LOWER(descripcion)) = ?', ['subdirectores'])
                  ->orWhereRaw('TRIM(LOWER(descripcion)) = ?', ['imex']);
            })
            ->whereRaw('TRIM(UPPER(compania)) != ?', ['INV'])
            ->whereRaw('TRIM(LOWER(COALESCE(categoria_rifa, \'\'))) != ?', ['no participa']);

        // Obtener IDs de guests elegibles
        $eligibleGuestIds = $allEligibleGuestsQuery->pluck('id')->toArray();
        $totalEligibleCount = count($eligibleGuestIds);

        // Mapear premios con datos optimizados
        $prizes = $prizes->map(function ($prize) use ($uniqueParticipantsByPrize, $totalEligibleCount) {
            // Usar el conteo pre-calculado de participantes únicos
            $uniqueParticipants = $uniqueParticipantsByPrize[$prize->id] ?? 0;
            
            // Contar ganadores (ya viene en withCount)
            $winnersCount = $prize->winners_count ?? 0;
            
            // El stock siempre es 1 o 0 (cada premio tiene stock=1 inicialmente)
            // Si stock=0, ya se rifó. Si stock=1, aún no se rifó.
            $originalStock = 1; // Cada premio se crea con stock=1
            $currentStock = $prize->stock; // Stock actual en BD (0 o 1)
            
            // Stock disponible: si hay ganadores o stock=0, entonces remaining_stock=0
            // Si no hay ganadores y stock=1, entonces remaining_stock=1
            $remainingStock = ($winnersCount > 0 || $currentStock == 0) ? 0 : 1;
            
            // Para eligible_count, usar el total de elegibles (todos los premios comparten los mismos elegibles en rifa general)
            // Esto es una aproximación, pero evita ejecutar la consulta pesada para cada premio
            $eligibleCount = $totalEligibleCount;
            
            return [
                'id' => $prize->id,
                'name' => $prize->name,
                'description' => $prize->description,
                'category' => $prize->category,
                'stock' => $originalStock, // Stock original (siempre 1)
                'current_stock' => $currentStock, // Stock actual en BD
                'value' => $prize->value,
                'image' => $prize->image,
                'participants_count' => $prize->raffle_entries_count, // Total de entradas
                'unique_participants_count' => $uniqueParticipants, // Participantes únicos
                'winners_count' => min($winnersCount, 1), // Máximo 1 ganador (stock=1)
                'eligible_count' => $eligibleCount,
                'remaining_stock' => $remainingStock, // 0 o 1
                'is_available' => $prize->isAvailable(),
                'can_raffle' => $eligibleCount > 0 && $prize->isAvailable()
            ];
        });

        $statistics = $this->raffleService->getRaffleStatistics($event);

        // Obtener estado de la rifa pública
        $publicRaffleStatus = 'pendiente';
        $publicRaffleCompleted = 0;
        $publicRaffleTotal = $prizes->count();
        
        if ($publicRaffleTotal > 0) {
            $publicRaffleCompleted = $prizes->filter(function ($prize) {
                return $prize['winners_count'] > 0;
            })->count();
            
            if ($publicRaffleCompleted === $publicRaffleTotal) {
                $publicRaffleStatus = 'completa';
            } elseif ($publicRaffleCompleted > 0) {
                $publicRaffleStatus = 'en_progreso';
            }
        }

        // Obtener estado de la rifa general
        $generalPrize = $this->raffleService->getOrCreateGeneralRafflePrize($event);
        $generalWinnersCount = RaffleEntry::where('event_id', $event->id)
            ->where('prize_id', $generalPrize->id)
            ->where('status', 'won')
            ->count();
        
        $generalRaffleStatus = $generalWinnersCount > 0 ? 'completa' : 'pendiente';

        return Inertia::render('Events/Raffle/Index', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
                'status' => $event->status,
                'start_date' => $event->start_date,
                'end_date' => $event->end_date
            ],
            'prizes' => $prizes,
            'statistics' => $statistics,
            'public_raffle_status' => $publicRaffleStatus,
            'public_raffle_completed' => $publicRaffleCompleted,
            'public_raffle_total' => $publicRaffleTotal,
            'general_raffle_status' => $generalRaffleStatus,
            'general_winners_count' => $generalWinnersCount,
            'total_prizes' => $statistics['total_prizes'] ?? 0
        ]);
    }

    public function reset(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $request->validate(['confirmed' => 'accepted']);

        $exitCode = Artisan::call('raffle:reset', [
            'event' => $event->id,
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            return back()->with('error', 'No se pudieron reiniciar las rifas. Consulta el registro de errores.');
        }

        return redirect()->route('events.raffle.index', $event)
            ->with('success', 'Se reiniciaron las rifas pública y general de este evento.');
    }

    /**
     * Display the public raffle interface.
     */
    public function drawCards(Event $event)
    {
        $this->authorize('view', $event);

        // Optimización: Pre-cargar todos los datos necesarios
        $prizes = $event->prizes()
            ->where('active', true)
            ->where('name', '!=', 'Rifa General') // Excluir el premio especial
            ->withCount(['raffleEntries', 'raffleEntries as winners_count' => function ($query) {
                $query->where('status', 'won');
            }])
            ->with(['raffleEntries' => function ($query) {
                $query->where('status', 'won')
                    ->with('guest')
                    ->orderBy('drawn_at', 'asc');
            }])
            ->get();

        // Pre-calcular todos los guests elegibles para rifa pública una sola vez
        // Obtener el evento con el premio IMEX si existe
        $event->load('prizes');
        $imexPrizeId = $event->imex_prize_id;

        // Pre-calcular guests elegibles base (sin filtrar por premio específico)
        // Cargar los guests completos con sus datos para filtrar en memoria
        $baseEligibleGuests = \App\Models\Guest::where('event_id', $event->id)
            ->whereHas('attendance')
            ->whereRaw('TRIM(UPPER(compania)) != ?', ['INV'])
            ->whereRaw('TRIM(LOWER(COALESCE(categoria_rifa, \'\'))) != ?', ['no participa'])
            ->where(function ($q) {
                $excludedDescriptions = ['ganadores previos', 'nuevo ingreso', 'directores'];
                foreach ($excludedDescriptions as $excluded) {
                    $q->whereRaw('TRIM(LOWER(descripcion)) != ?', [$excluded]);
                }
            })
            ->whereDoesntHave('raffleEntries', function ($q) use ($event) {
                $q->where('event_id', $event->id)
                  ->where('status', 'won');
            })
            ->get(['id', 'compania', 'descripcion', 'categoria_rifa']);

        // Pre-calcular elegibles por premio (considerando reglas específicas)
        $eligibleCountsByPrize = [];
        foreach ($prizes as $prize) {
            $isIMEXPrize = $imexPrizeId === $prize->id;
            $isAutomovil = strtolower(trim($prize->name)) === 'automovil';
            
            // Filtrar elegibles según reglas específicas del premio (en memoria)
            $eligibleForPrize = $baseEligibleGuests;
            
            // Si es automóvil, excluir IMEX y Subdirectores
            if ($isAutomovil) {
                $eligibleForPrize = $eligibleForPrize->filter(function ($guest) use ($prize) {
                    $descripcion = strtolower(trim($guest->descripcion ?? ''));
                    return $descripcion !== 'subdirectores'
                        && $this->raffleService->isGuestAllowedForPrize($prize, $guest);
                });
            }
            
            $eligibleCountsByPrize[$prize->id] = $eligibleForPrize->count();
        }

        // Mapear premios con datos optimizados
        $prizes = $prizes->map(function ($prize) use ($eligibleCountsByPrize) {
            // Obtener ganadores ordenados por drawn_at ascendente
            $winners = $prize->raffleEntries
                ->where('status', 'won')
                ->sortBy('drawn_at')
                ->values()
                ->map(function ($entry) {
                    return [
                        'id' => $entry->guest->id,
                        'name' => $entry->guest->nombre_completo,
                        'company' => $entry->guest->compania,
                        'employee_number' => $entry->guest->numero_empleado,
                        'drawn_at' => $entry->drawn_at?->format('d/m/Y H:i:s'),
                    ];
                });
            
            // El stock siempre es 1 según el usuario
            $originalStock = 1;
            
            // Usar el conteo pre-calculado
            $eligibleCount = $eligibleCountsByPrize[$prize->id] ?? 0;
            
            return [
                'id' => $prize->id,
                'name' => $prize->name,
                'description' => $prize->description,
                'category' => $prize->category,
                'stock' => $originalStock, // Stock siempre es 1 para mostrar 1 card
                'current_stock' => $prize->stock, // Stock actual en BD
                'value' => $prize->value,
                'image' => $prize->image,
                'participants_count' => $prize->raffle_entries_count,
                'winners_count' => $prize->winners_count,
                'winners' => $winners->toArray(),
                'eligible_count' => $eligibleCount,
                'remaining_stock' => $prize->stock,
                'is_available' => $prize->active,
                'can_raffle' => $eligibleCount > 0 && $prize->active
            ];
        });

        return Inertia::render('Events/Draw/Cards', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
            ],
            'raffleSettings' => app(\App\Services\RaffleAppearanceService::class)->payloadFor($event),
            'prizes' => $prizes
        ]);
    }

    /**
     * Show raffle configuration for a specific prize.
     */
    public function show(Event $event, Prize $prize)
    {
        $this->authorize('view', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        // RIFA PÚBLICA: usar tipo 'public' (las rifas desde esta interfaz son públicas)
        $eligibleGuests = $this->raffleService->getEligibleGuests($prize, 'public');
        $validation = $this->raffleService->validatePrize($prize, 'public');
        $results = $this->raffleService->getPrizeResults($prize);

        return Inertia::render('Events/Raffle/Show', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
            ],
            'prize' => [
                'id' => $prize->id,
                'name' => $prize->name,
                'description' => $prize->description,
                'category' => $prize->category,
                'stock' => 1, // Stock original siempre es 1
                'current_stock' => $prize->stock, // Stock actual en BD (0 o 1)
                'value' => $prize->value,
                'image' => $prize->image,
                'stock_percentage' => $prize->getStockPercentage()
            ],
            'eligible_guests' => $eligibleGuests->map(function ($guest) {
                return [
                    'id' => $guest->id,
                    'name' => $guest->full_name,
                    'employee_number' => $guest->numero_empleado,
                    'work_area' => $guest->puesto,
                    'email' => $guest->email,
                    'attended_at' => $guest->attendance?->created_at->format('d/m/Y H:i')
                ];
            }),
            'validation' => $validation,
            'results' => $results
        ]);
    }

    /**
     * Create raffle entries for eligible guests.
     */
    public function createEntries(Request $request, Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        try {
            // Validate prize before creating entries
            $validation = $this->raffleService->validatePrize($prize, 'public');
            
            if (!$validation['can_raffle']) {
                return back()->with('error', $validation['messages'][0] ?? 'No se puede crear la rifa para este premio.');
            }

            $result = $this->raffleService->createRaffleEntries($prize, 'public');

            if (!$result['success']) {
                return back()->with('error', $result['error']);
            }

            return back()->with('success', "Se crearon {$result['entries_created']} participaciones para la rifa del premio \"{$prize->name}\".");
            
        } catch (Exception $e) {
            return back()->with('error', 'Error al crear las participaciones: ' . $e->getMessage());
        }
    }

    /**
     * Execute a raffle draw.
     */
    public function draw(Request $request, Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1|max:' . $prize->stock,
            'send_notification' => 'boolean'
        ]);

        try {
            $result = $this->raffleService->drawRaffle($prize, $validated['quantity'], $validated['send_notification'] ?? true, 'public');
            if (!$result['success']) {
                return response()->json(['success' => false, 'message' => $result['error']], 422);
            }

            $winners = collect($result['winners']);
            $winnerNames = $winners->pluck('guest.full_name')->implode(', ');
            $message = "¡Rifa realizada exitosamente! Ganadores: {$winnerNames}";

            if ($validated['send_notification'] ?? true) {
                $message .= ' (se enviarán notificaciones por email)';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'winners' => $winners->map(function ($entry) {
                    return [
                        'id' => $entry->id,
                        'guest' => [
                            'id' => $entry->guest->id,
                            'name' => $entry->guest->full_name,
                            'employee_number' => $entry->guest->numero_empleado,
                            'work_area' => $entry->guest->puesto,
                            'email' => $entry->guest->email
                        ],
                        'drawn_at' => $entry->drawn_at->format('d/m/Y H:i:s'),
                    ];
                }),
                'remaining_stock' => $prize->fresh()->stock
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al realizar la rifa: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Cancel a raffle (mark all entries as cancelled).
     */
    public function cancel(Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        try {
            $result = $this->raffleService->cancelRaffle($prize);

            return back()->with('success', "Rifa cancelada exitosamente. Se cancelaron {$result['cancelled']} participaciones.");
            
        } catch (Exception $e) {
            return back()->with('error', 'Error al cancelar la rifa: ' . $e->getMessage());
        }
    }

    /**
     * Get raffle entries for a prize.
     */
    public function entries(Event $event, Prize $prize)
    {
        $this->authorize('view', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        $entries = $prize->raffleEntries()
            ->with('guest')
            ->orderBy('status', 'desc')
            ->orderBy('drawn_at', 'desc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($entry) {
                return [
                    'id' => $entry->id,
                    'guest' => [
                        'id' => $entry->guest->id,
                        'name' => $entry->guest->full_name,
                        'employee_number' => $entry->guest->numero_empleado,
                        'work_area' => $entry->guest->puesto,
                        'email' => $entry->guest->email
                    ],
                    'status' => $entry->status,
                    'drawn_at' => $entry->drawn_at?->format('d/m/Y H:i:s'),
                    'created_at' => $entry->created_at->format('d/m/Y H:i:s')
                ];
            });

        return response()->json([
            'entries' => $entries,
            'summary' => [
                'total' => $entries->count(),
                'winners' => $entries->where('status', 'won')->count(),
                'pending' => $entries->where('status', 'pending')->count(),
                'cancelled' => $entries->where('status', 'cancelled')->count()
            ]
        ]);
    }

    /**
     * Reset a specific raffle entry (mark as pending).
     */
    public function resetEntry(Event $event, Prize $prize, RaffleEntry $entry)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id || $entry->prize_id !== $prize->id) {
            abort(404);
        }

        if ($entry->status !== 'won') {
            return back()->with('error', 'Solo se pueden resetear participaciones ganadoras.');
        }

        $updates = [
            'status' => 'pending',
            'drawn_at' => null,
            'general_raffle_prize_id' => null,
        ];
        if ($entry->general_raffle_prize_id) {
            $updates += ['prize_delivered' => false, 'delivered_at' => null, 'delivered_by' => null];
        }
        $entry->update($updates);

        return back()->with('success', 'Participación reseteada exitosamente.');
    }

    /**
     * Delete a specific raffle entry.
     */
    public function deleteEntry(Event $event, Prize $prize, RaffleEntry $entry)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id || $entry->prize_id !== $prize->id) {
            abort(404);
        }

        // Don't allow deletion of winner entries
        if ($entry->status === 'won') {
            return back()->with('error', 'No se pueden eliminar participaciones ganadoras.');
        }

        $entry->delete();

        return back()->with('success', 'Participación eliminada exitosamente.');
    }

    /**
     * Manual winner selection for a prize.
     */
    public function selectWinner(Request $request, Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        $validated = $request->validate([
            'guest_id' => 'required|exists:guests,id',
            'send_notification' => 'boolean'
        ]);

        // Verify guest is eligible and has an entry
        $guest = Guest::findOrFail($validated['guest_id']);
        
        if ($guest->event_id !== $event->id) {
            abort(404);
        }

        $entry = RaffleEntry::where('prize_id', $prize->id)
            ->where('guest_id', $guest->id)
            ->where('status', 'pending')
            ->first();

        if (!$entry) {
            return back()->with('error', 'El invitado seleccionado no tiene una participación válida para este premio.');
        }

        try {
            $error = DB::transaction(function () use ($event, $prize, $guest, $entry) {
                Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
                $entry->refresh();
                $guest->refresh();
                if ($entry->status !== 'pending') {
                    return 'El invitado seleccionado ya no tiene una participación pendiente.';
                }
                if (!$this->raffleService->isGuestAllowedForPrize($prize, $guest)) {
                    return 'El invitado no puede participar por el automóvil.';
                }
                if ($prize->name !== 'Rifa General'
                    && ($error = $this->raffleService->publicImexWinnerError($prize, $guest))) {
                    return $error;
                }
                if ($prize->name === 'Rifa General'
                    && ($error = $this->raffleService->generalImexWinnerError($prize, $guest))) {
                    return $error;
                }
                $entry->update(['status' => 'won', 'drawn_at' => now()]);
                return null;
            });

            if ($error) {
                return back()->with('error', $error);
            }

            // Send notification if requested
            if ($validated['send_notification'] ?? true) {
                $this->raffleService->notifyWinner($entry);
            }

            $message = "¡{$guest->full_name} seleccionado como ganador manualmente!";
            if ($validated['send_notification'] ?? true) {
                $message .= ' (se enviará notificación por email)';
            }

            return back()->with('success', $message);

        } catch (Exception $e) {
            return back()->with('error', 'Error al seleccionar ganador: ' . $e->getMessage());
        }
    }

    /**
     * Get live raffle data for real-time updates.
     */
    public function liveData(Event $event)
    {
        $this->authorize('view', $event);

        $statistics = $this->raffleService->getRaffleStatistics($event);
        
        $recentWinners = RaffleEntry::with(['guest', 'prize'])
            ->where('event_id', $event->id)
            ->where('status', 'won')
            ->whereHas('prize') // Solo entradas con premio (incluye Rifa General)
            ->orderBy('drawn_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($entry) {
                return [
                    'guest_name' => $entry->guest->full_name,
                    'prize_name' => $entry->prize->name,
                    'drawn_at' => $entry->drawn_at->format('H:i:s'),
                ];
            });

        return response()->json([
            'statistics' => $statistics,
            'recent_winners' => $recentWinners
        ]);
    }

    /**
     * Get all attendees (guests with attendance) for an event.
     * If prize_id is provided, only return eligible guests for that prize.
     */
    public function getAttendees(Event $event, Request $request)
    {
        $this->authorize('view', $event);

        $prizeId = $request->query('prize_id');
        $raffleType = $request->query('raffle_type', 'public'); // 'public' o 'general'

        // Si se proporciona un prize_id, usar las reglas de elegibilidad
        if ($prizeId) {
            $prize = Prize::where('event_id', $event->id)
                ->where('id', $prizeId)
                ->first();

            if ($prize) {
                // Obtener guests elegibles usando las mismas reglas que se usan para la rifa
                $eligibleGuests = $this->raffleService->getEligibleGuests($prize, $raffleType);
                
                $attendees = $eligibleGuests->map(function ($guest) {
                    return [
                        'id' => $guest->id,
                        'name' => $guest->nombre_completo,
                        'employee_number' => $guest->numero_empleado,
                        'email' => $guest->correo,
                        'compania' => $guest->compania,	
                    ];
                });

                return response()->json([
                    'attendees' => $attendees,
                    'total' => $attendees->count()
                ]);
            }
        }

        // Si no hay prize_id, devolver todos los asistentes (comportamiento original)
        $attendees = $event->guests()
            ->whereHas('attendance')
            ->get()
            ->map(function ($guest) {
                return [
                    'id' => $guest->id,
                    'name' => $guest->nombre_completo,
                    'employee_number' => $guest->numero_empleado,
                    'email' => $guest->correo,
                    'compania' => $guest->compania,	
                ];
            });

        return response()->json([
            'attendees' => $attendees,
            'total' => $attendees->count()
        ]);
    }

    /**
     * Execute a single raffle draw and return the winner.
     */
    public function drawSingle(Request $request, Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        try {
            $validated = $request->validate([
                'card_index' => 'nullable|integer|min:0',
                'reset_previous' => 'boolean'
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            // Resetear ganador anterior si es necesario
            if ($validated['reset_previous'] ?? false) {
                $this->resetPreviousWinner($prize, $validated['card_index'] ?? 0);
            }

            // Asegurar que hay participaciones pendientes
            $pendingEntries = $this->ensurePendingEntries($prize);
            if ($pendingEntries === false) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudieron crear participaciones pendientes para este premio.'
                ], 422);
            }

            // Seleccionar ganador temporalmente (sin guardar en BD)
            $prize->refresh();
            $result = $this->raffleService->selectWinnerTemporary($prize, 'public');

            if (!$result['success']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $result['error'] ?? 'Error al realizar la rifa',
                    'details' => $result
                ], 422);
            }

            $winnerEntry = $result['winner'];
            $prize->refresh();
            DB::commit();

            return response()->json([
                'success' => true,
                'winner' => [
                    'id' => $winnerEntry->guest->id,
                    'name' => $winnerEntry->guest->nombre_completo,
                    'employee_number' => $winnerEntry->guest->numero_empleado,
                    'email' => $winnerEntry->guest->correo,
                    'compania' => $winnerEntry->guest->compania,
                ],
                'entry_id' => $winnerEntry->id, // ID de la entrada para confirmar después
                'remaining_stock' => $prize->stock,
                'winners_count' => $prize->raffleEntries()->where('status', 'won')->count()
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            DB::rollBack();
            
            // Log del error completo para debugging
            \Log::error('Error en drawSingle', [
                'event_id' => $event->id,
                'prize_id' => $prize->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al realizar la rifa: ' . $e->getMessage(),
                'error_type' => get_class($e)
            ], 422);
        }
    }

    /**
     * Confirm and save a previously selected winner to database.
     */
    public function confirmWinner(Request $request, Event $event, Prize $prize)
    {
        $this->authorize('update', $event);

        if ($prize->event_id !== $event->id) {
            abort(404);
        }

        try {
            $validated = $request->validate([
                'entry_id' => 'required|integer|exists:raffle_entries,id',
                'send_notification' => 'boolean'
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        }

        try {
            $result = $this->raffleService->confirmWinner(
                $prize, 
                $validated['entry_id'], 
                $validated['send_notification'] ?? true
            );

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['error'] ?? 'Error al confirmar el ganador'
                ], 422);
            }

            $prize->refresh();
            $winner = $result['winner'];

            return response()->json([
                'success' => true,
                'message' => 'Ganador confirmado exitosamente',
                'winner' => [
                    'id' => $winner->guest->id,
                    'name' => $winner->guest->nombre_completo,
                    'employee_number' => $winner->guest->numero_empleado,
                    'email' => $winner->guest->correo,
                    'compania' => $winner->guest->compania,
                ],
                'remaining_stock' => $prize->stock,
                'winners_count' => $prize->raffleEntries()->where('status', 'won')->count()
            ]);

        } catch (Exception $e) {
            \Log::error('Error en confirmWinner', [
                'event_id' => $event->id,
                'prize_id' => $prize->id,
                'entry_id' => $validated['entry_id'] ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al confirmar el ganador: ' . $e->getMessage(),
                'error_type' => get_class($e)
            ], 422);
        }
    }

    /**
     * Display the general raffle interface.
     */
    public function drawGeneral(Event $event)
    {
        $this->authorize('view', $event);

        // Obtener el premio especial "Rifa General"
        $generalPrize = $this->raffleService->getOrCreateGeneralRafflePrize($event);

        // Obtener ganadores de la rifa general (usando el premio especial)
        // Ordenar por position para mantener las posiciones consistentes
        $winners = RaffleEntry::where('event_id', $event->id)
            ->where('prize_id', $generalPrize->id)
            ->where('status', 'won')
            ->with(['guest', 'generalRafflePrize'])
            ->orderBy('position', 'asc')
            ->orderBy('drawn_at', 'asc') // Fallback para ganadores sin position
            ->get()
            ->map(function ($entry) {
                return [
                    'id' => $entry->guest->id,
                    'name' => $entry->guest->nombre_completo,
                    'prize_name' => $entry->generalRafflePrize?->name,
                    'company' => $entry->guest->compania,
                    'employee_number' => $entry->guest->numero_empleado,
                    'position' => $entry->position,
                    'drawn_at' => $entry->drawn_at?->format('d/m/Y H:i:s'),
                    'prize_delivered' => $entry->prize_delivered,
                    'delivered_at' => $entry->delivered_at?->format('d/m/Y H:i:s'),
                ];
            });

        // Obtener invitados elegibles
        $eligibleGuests = $this->raffleService->getEligibleGuestsForGeneralRaffle($event);
        
        $existingImexWinnersCount = $this->raffleService->countGeneralImexWinners($event->id);
        
        // Separar invitados elegibles en IMEX y no-IMEX
        $imexEligibleGuests = $eligibleGuests->filter(function ($guest) {
            return $this->raffleService->isImexGuest($guest);
        });
        
        $nonImexEligibleGuests = $eligibleGuests->reject(function ($guest) {
            return $this->raffleService->isImexGuest($guest);
        });
        
        // Calcular eligible_count considerando la limitación de 2 ganadores IMEX
        $imexSlotsAvailable = max(0, RaffleService::GENERAL_IMEX_WINNER_LIMIT - $existingImexWinnersCount);
        $imexEligibleCount = min($imexSlotsAvailable, $imexEligibleGuests->count());
        $eligibleCount = $imexEligibleCount + $nonImexEligibleGuests->count();
        
        // Verificar si ya hay ganadores
        $hasWinners = $winners->count() > 0;
        $unassignedWinnersCount = $winners->whereNull('prize_name')->count();
        $availablePrizesCount = $this->raffleService->availableGeneralRafflePrizes($event)->count();
        
        // Verificar si se puede rifar (hay invitados elegibles y no hay ganadores o se permite volver a rifar)
        $canRaffle = $eligibleCount > 0 && $availablePrizesCount > 0 && $unassignedWinnersCount === 0;

        return Inertia::render('Events/Draw/General', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
            ],
            'winners' => $winners->toArray(),
            'winners_count' => $winners->count(),
            'eligible_count' => $eligibleCount,
            'can_raffle' => $canRaffle,
            'general_prizes_count' => $event->generalRafflePrizes()->count(),
            'available_prizes_count' => $availablePrizesCount,
            'unassigned_winners_count' => $unassignedWinnersCount,
            'has_winners' => $hasWinners
        ]);
    }

    public function assignGeneralPrizes(Event $event)
    {
        $this->authorize('update', $event);
        $result = $this->raffleService->assignPrizesToExistingGeneralWinners($event);

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        if ($result['remaining'] > 0) {
            return back()->with('error', "Se asignaron {$result['assigned']} premios. Faltan {$result['remaining']} ganadores; importa más premios activos.");
        }

        return back()->with('success', "Se asignaron {$result['assigned']} premios a ganadores anteriores.");
    }

    /**
     * Execute the general raffle draw (15 winners).
     */
    public function executeGeneralDraw(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        // Obtener invitados elegibles para validar el máximo
        $eligibleGuests = $this->raffleService->getEligibleGuestsForGeneralRaffle($event);
        $maxWinners = $eligibleGuests->count();

        $validated = $request->validate([
            'winners_count' => 'required|integer|min:1|max:' . $maxWinners,
            'send_notification' => 'boolean',
            'reset_previous' => 'boolean'
        ]);

        try {
            $winnersCount = $validated['winners_count'];
            $sendNotification = $validated['send_notification'] ?? false;
            $resetPrevious = $validated['reset_previous'] ?? false;

            // Realizar el sorteo
            $result = $this->raffleService->drawGeneralRaffle($event, $winnersCount, $sendNotification, $resetPrevious);

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['error']
                ], 422);
            }

            $winnerNames = $result['winners']->map(function ($entry) {
                return $entry->guest->nombre_completo;
            })->implode(', ');

            $message = "¡Rifa general realizada exitosamente! Se seleccionaron {$result['winners_count']} ganadores.";

            return response()->json([
                'success' => true,
                'message' => $message,
                'winners' => $result['winners']->map(function ($entry) {
                    return [
                        'id' => $entry->guest->id,
                        'name' => $entry->guest->nombre_completo,
                        'prize_name' => $entry->generalRafflePrize->name,
                        'company' => $entry->guest->compania,
                        'employee_number' => $entry->guest->numero_empleado,
                        'email' => $entry->guest->correo,
                        'position' => $entry->position,
                        'drawn_at' => $entry->drawn_at->format('d/m/Y H:i:s'),
                    ];
                })->sortBy('position')->values(),
                'winners_count' => $result['winners_count']
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            \Log::error('Error en executeGeneralDraw', [
                'event_id' => $event->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al realizar la rifa general: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Re-seleccionar un ganador específico de la rifa general.
     * Mantiene los otros 14 ganadores intactos.
     */
    public function reselectGeneralWinner(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $validated = $request->validate([
            'guest_id' => 'required|exists:guests,id'
        ]);

        try {
            DB::beginTransaction();
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            // Obtener el premio especial "Rifa General"
            $generalPrize = $this->raffleService->getOrCreateGeneralRafflePrize($event);

            // Verificar que el guest pertenece al evento
            $guest = Guest::findOrFail($validated['guest_id']);
            if ($guest->event_id !== $event->id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El invitado no pertenece a este evento.'
                ], 422);
            }

            // Obtener la entrada ganadora actual del guest
            $currentWinnerEntry = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->where('guest_id', $guest->id)
                ->where('status', 'won')
                ->first();

            if (!$currentWinnerEntry) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El invitado seleccionado no es un ganador actual de la rifa general.'
                ], 422);
            }

            if ($currentWinnerEntry->prize_delivered || !$currentWinnerEntry->general_raffle_prize_id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede reemplazar un ganador con premio entregado o sin premio asignado.'
                ], 422);
            }

            // Obtener los IDs de los otros ganadores (para excluirlos del nuevo sorteo)
            $otherWinnersIds = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->where('status', 'won')
                ->where('guest_id', '!=', $guest->id)
                ->pluck('guest_id')
                ->toArray();

            // Guardar el drawn_at y position original para conservar la posición en la fila
            $originalDrawnAt = $currentWinnerEntry->drawn_at;
            $originalPosition = $currentWinnerEntry->position;
            $originalPrizeId = $currentWinnerEntry->general_raffle_prize_id;

            // Resetear el ganador actual (marcar como pending, limpiar position)
            $currentWinnerEntry->update([
                'status' => 'pending',
                'drawn_at' => null,
                'position' => null,
                'general_raffle_prize_id' => null,
            ]);
            $currentWinnerEntry->refresh();

            // Marcar el log del ganador anterior como no confirmado (Reemplazado)
            RaffleLog::where('prize_id', $generalPrize->id)
                ->where('guest_id', $guest->id)
                ->where('confirmed', true)
                ->update(['confirmed' => false]);

            // Obtener invitados elegibles para la rifa general (excluyendo los otros ganadores)
            $eligibleGuests = $this->raffleService->getEligibleGuestsForGeneralRaffle($event)
                ->whereNotIn('id', $otherWinnersIds);

            // Obtener IDs de elegibles
            $eligibleGuestIds = $eligibleGuests->pluck('id')->toArray();
            
            if (empty($eligibleGuestIds)) {
                DB::rollBack();
                
                return response()->json([
                    'success' => false,
                    'message' => 'No hay participantes elegibles disponibles para reemplazar este ganador. Se mantiene el ganador original.'
                ], 422);
            }
            
            // Obtener entradas existentes para estos elegibles
            $existingEntries = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->whereIn('guest_id', $eligibleGuestIds)
                ->get()
                ->keyBy('guest_id');
            
            // Crear entradas solo para elegibles que no las tengan
            $guestsToCreateEntries = $eligibleGuests->filter(function ($guest) use ($existingEntries) {
                return !$existingEntries->has($guest->id);
            });
            
            // Crear entradas en batch si hay algunas que faltan
            if ($guestsToCreateEntries->isNotEmpty()) {
                foreach ($guestsToCreateEntries as $eligibleGuest) {
                    RaffleEntry::enterRaffle($eligibleGuest, $generalPrize, [
                        'auto_entered' => true,
                        'entered_by' => 'system',
                        'raffle_type' => 'general'
                    ]);
                }
            }
            
            // Resetear entradas que no estén en estado 'pending' (excepto las de otros ganadores)
            RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->whereIn('guest_id', $eligibleGuestIds)
                ->where('status', '!=', 'pending')
                ->whereNotIn('guest_id', $otherWinnersIds)
                ->update([
                    'status' => 'pending',
                    'drawn_at' => null
                ]);
            
            // Obtener todas las entradas pendientes de los elegibles (excluyendo los otros ganadores)
            $pendingEntries = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->where('status', 'pending')
                ->whereIn('guest_id', $eligibleGuestIds)
                ->whereNotIn('guest_id', $otherWinnersIds)
                ->with('guest')
                ->get();

            // Asegurar que la entrada del guest actual esté incluida (ya está como pending)
            if (!$pendingEntries->contains('id', $currentWinnerEntry->id)) {
                $currentWinnerEntry->load('guest');
                $pendingEntries->push($currentWinnerEntry);
            }

            $currentImexWinnersCount = $this->raffleService->countGeneralImexWinners($event->id);

            // Contar cuántos ganadores Subdirectores hay actualmente (excluyendo el que se está reemplazando)
            $currentSubdirectoresWinnersCount = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->where('status', 'won')
                ->where('guest_id', '!=', $guest->id)
                ->whereHas('guest', function ($q) {
                    $q->whereRaw('TRIM(LOWER(descripcion)) = ?', ['subdirectores']);
                })
                ->count();

            // Verificar si el ganador actual es Subdirector
            $currentWinnerIsSubdirector = strtolower(trim($guest->descripcion ?? '')) === 'subdirectores';

            // Filtrar para asegurar que solo incluimos elegibles
            // REGLA IMEX: Debe haber solo 2 ganadores IMEX (obligatorio)
            // REGLA SUBDIRECTORES: Máximo 2 ganadores Subdirectores (opcional)
            $eligibleEntries = $pendingEntries->filter(function ($entry) use ($eligibleGuests, $guest, $generalPrize, $currentImexWinnersCount, $currentSubdirectoresWinnersCount, $currentWinnerIsSubdirector) {
                // Excluir al guest actual de la selección (no puede re-seleccionarse a sí mismo)
                if ($entry->guest_id === $guest->id) {
                    return false;
                }

                // Verificar que el guest es elegible
                if (!$eligibleGuests->contains('id', $entry->guest_id)
                    || !$this->raffleService->isEntryEligibleForGeneralRaffle($entry, $generalPrize)) {
                    return false;
                }

                $entryIsImex = $this->raffleService->isImexGuest($entry->guest);
                $entryIsSubdirector = strtolower(trim($entry->guest->descripcion ?? '')) === 'subdirectores';

                if ($currentImexWinnersCount >= RaffleService::GENERAL_IMEX_WINNER_LIMIT && $entryIsImex) {
                    return false;
                }

                // REGLA SUBDIRECTORES: Si ya hay 2 ganadores Subdirectores y el ganador actual NO es Subdirector,
                // entonces el nuevo ganador NO puede ser Subdirector
                if ($currentSubdirectoresWinnersCount >= 2 && !$currentWinnerIsSubdirector) {
                    if ($entryIsSubdirector) {
                        return false; // No permitir más ganadores Subdirectores
                    }
                }

                // REGLA SUBDIRECTORES: Si ya hay 2 ganadores Subdirectores y el ganador actual ES Subdirector,
                // entonces el nuevo ganador NO puede ser Subdirector (para mantener máximo 2)
                if ($currentSubdirectoresWinnersCount >= 2 && $currentWinnerIsSubdirector) {
                    if ($entryIsSubdirector) {
                        return false; // No permitir más ganadores Subdirectores
                    }
                }

                return true;
            });

            if ($eligibleEntries->isEmpty()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'No hay otros participantes elegibles disponibles para reemplazar este ganador. Se mantiene el ganador original.'
                ], 422);
            }

            // Seleccionar un nuevo ganador aleatoriamente (excluyendo al ganador actual)
            $newWinnerEntry = $eligibleEntries->random();

            // Preparar metadata
            $existingMetadata = $newWinnerEntry->raffle_metadata ?? [];
            $drawnAtForMetadata = ($originalDrawnAt ?? now())->toIso8601String();
            $newMetadata = array_merge($existingMetadata, [
                'raffle_type' => 'general',
                'drawn_at' => $drawnAtForMetadata,
                'reselect' => true,
                'replaced_guest_id' => $guest->id,
                'original_position_preserved' => true,
                'inherited_position' => $originalPosition
            ]);

            // Marcar el nuevo ganador heredando la posición del ganador anterior
            $newWinnerEntry->status = 'won';
            $newWinnerEntry->position = $originalPosition; // Heredar la posición
            $newWinnerEntry->general_raffle_prize_id = $originalPrizeId;
            $newWinnerEntry->drawn_at = $originalDrawnAt ?? Carbon::now();
            $newWinnerEntry->raffle_metadata = $newMetadata;
            $newWinnerEntry->save();
            
            // Refrescar la entrada para obtener los datos actualizados
            $newWinnerEntry->refresh();
            $newWinnerEntry->load('guest');

            // Crear log del nuevo ganador en la rifa general (confirmado)
            RaffleLog::create([
                'event_id' => $event->id,
                'user_id' => Auth::id(),
                'prize_id' => $generalPrize->id,
                'guest_id' => $newWinnerEntry->guest_id,
                'raffle_type' => 'general',
                'confirmed' => true,
            ]);

            // Confirmar la transacción
            DB::commit();
            
            // Verificar que se guardó correctamente
            $newWinnerEntry->refresh();
            if ($newWinnerEntry->status !== 'won') {
                \Log::error('Error: El ganador no se guardó correctamente', [
                    'entry_id' => $newWinnerEntry->id,
                    'status' => $newWinnerEntry->status
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Ganador re-seleccionado exitosamente.',
                'winner' => [
                    'id' => $newWinnerEntry->guest->id,
                    'name' => $newWinnerEntry->guest->nombre_completo,
                    'prize_name' => $newWinnerEntry->generalRafflePrize->name,
                    'company' => $newWinnerEntry->guest->compania,
                    'employee_number' => $newWinnerEntry->guest->numero_empleado,
                    'email' => $newWinnerEntry->guest->correo,
                    'position' => $newWinnerEntry->position,
                    'drawn_at' => $newWinnerEntry->drawn_at->format('d/m/Y H:i:s'),
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            DB::rollBack();
            \Log::error('Error en reselectGeneralWinner', [
                'event_id' => $event->id,
                'guest_id' => $request->input('guest_id'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al re-seleccionar ganador: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mark prize as delivered for a winner
     */
    public function markPrizeAsDelivered(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $validated = $request->validate([
            'guest_id' => 'required|exists:guests,id'
        ]);

        try {
            DB::beginTransaction();
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            // Obtener el premio especial "Rifa General"
            $generalPrize = $this->raffleService->getOrCreateGeneralRafflePrize($event);

            // Verificar que el guest pertenece al evento
            $guest = Guest::findOrFail($validated['guest_id']);
            if ($guest->event_id !== $event->id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El invitado no pertenece a este evento.'
                ], 422);
            }

            // Obtener la entrada ganadora del guest
            $winnerEntry = RaffleEntry::where('event_id', $event->id)
                ->where('prize_id', $generalPrize->id)
                ->where('guest_id', $guest->id)
                ->where('status', 'won')
                ->first();

            if (!$winnerEntry) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El invitado seleccionado no es un ganador de la rifa general.'
                ], 422);
            }

            if (!$winnerEntry->general_raffle_prize_id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El ganador aún no tiene un premio asignado.'
                ], 422);
            }

            // Verificar si ya fue marcado como entregado
            if ($winnerEntry->isDelivered()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'El premio ya fue marcado como entregado anteriormente.'
                ], 422);
            }

            // Marcar como entregado
            $winnerEntry->markAsDelivered();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Premio marcado como entregado exitosamente.',
                'delivered_at' => $winnerEntry->delivered_at->format('d/m/Y H:i:s'),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error de validación: ' . $e->getMessage(),
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            DB::rollBack();
            \Log::error('Error en markPrizeAsDelivered', [
                'event_id' => $event->id,
                'guest_id' => $request->input('guest_id'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al marcar premio como entregado: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resetear un ganador anterior específico
     */
    private function resetPreviousWinner(Prize $prize, int $cardIndex): void
    {
        $winners = RaffleEntry::where('prize_id', $prize->id)
            ->where('status', 'won')
            ->orderBy('drawn_at', 'asc')
            ->get();

        if ($cardIndex < $winners->count()) {
            $previousWinner = $winners[$cardIndex];
            $previousWinner->update([
                'status' => 'pending',
                'drawn_at' => null,
            ]);
            
            $prize->increment('stock', 1);
            
            // Resetear todas las entradas "lost" para permitir nueva participación
            RaffleEntry::where('prize_id', $prize->id)
                ->where('status', 'lost')
                ->update([
                    'status' => 'pending',
                    'drawn_at' => null
                ]);
        }
        
        $prize->refresh();
    }

    /**
     * Asegurar que hay participaciones pendientes, creándolas si es necesario
     */
    private function ensurePendingEntries(Prize $prize): bool
    {
        $pendingEntries = RaffleEntry::where('prize_id', $prize->id)
            ->where('status', 'pending')
            ->count();

        if ($pendingEntries > 0) {
            return true;
        }

        // Intentar resetear entradas "lost"
        $lostEntries = RaffleEntry::where('prize_id', $prize->id)
            ->where('status', 'lost')
            ->count();
        
        if ($lostEntries > 0) {
            RaffleEntry::where('prize_id', $prize->id)
                ->where('status', 'lost')
                ->update([
                    'status' => 'pending',
                    'drawn_at' => null
                ]);
            
            $prize->refresh();
            if ($prize->stock <= 0) {
                $prize->increment('stock', 1);
                $prize->refresh();
            }
            
            $pendingEntries = RaffleEntry::where('prize_id', $prize->id)
                ->where('status', 'pending')
                ->count();
        }
        
        // Si aún no hay pendientes, crear nuevas participaciones
        if ($pendingEntries === 0) {
            $createResult = $this->raffleService->createRaffleEntries($prize, 'public');
            
            if (!$createResult['success']) {
                return false;
            }
            
            $pendingEntries = RaffleEntry::where('prize_id', $prize->id)
                ->where('status', 'pending')
                ->count();
            
            if ($pendingEntries === 0) {
                return false;
            }
        }
        
        return true;
    }

    /**
     * Get raffle logs for an event (JSON API)
     */
    public function logs(Event $event)
    {
        $this->authorize('view', $event);

        $logs = RaffleLog::where('event_id', $event->id)
            ->with(['prize', 'guest', 'user'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($log) {
                return [
                    'id' => $log->id,
                    'raffle_type' => $log->raffle_type,
                    'confirmed' => $log->confirmed,
                    'created_at' => $log->created_at->format('d/m/Y H:i:s'),
                    'prize' => $log->prize ? [
                        'id' => $log->prize->id,
                        'name' => $log->prize->name,
                    ] : null,
                    'guest' => $log->guest ? [
                        'id' => $log->guest->id,
                        'name' => $log->guest->full_name,
                        'employee_number' => $log->guest->numero_empleado,
                        'compania' => $log->guest->compania,
                    ] : null,
                    'user' => $log->user ? [
                        'id' => $log->user->id,
                        'name' => $log->user->name,
                    ] : null,
                ];
            });

        return response()->json([
            'logs' => $logs,
            'total' => $logs->count(),
        ]);
    }

    /**
     * Display raffle logs page for an event
     */
    public function logsPage(Event $event)
    {
        $this->authorize('view', $event);

        $logs = RaffleLog::where('event_id', $event->id)
            ->with(['prize', 'guest', 'user'])
            ->orderBy('created_at', 'desc')
            ->get();
        $prizeNames = $this->raffleLogPrizeNames($event, $logs);

        $logs = $logs
            ->map(function ($log) use ($prizeNames) {
                return [
                    'id' => $log->id,
                    'raffle_type' => $log->raffle_type,
                    'confirmed' => $log->confirmed,
                    'created_at' => $log->created_at->format('d/m/Y H:i:s'),
                    'prize' => $log->prize ? [
                        'id' => $log->prize->id,
                        'name' => $prizeNames[$log->id],
                    ] : null,
                    'guest' => $log->guest ? [
                        'id' => $log->guest->id,
                        'name' => $log->guest->full_name,
                        'employee_number' => $log->guest->numero_empleado,
                        'compania' => $log->guest->compania,
                        'categoria_rifa' => $log->guest->categoria_rifa,
                        'descripcion' => $log->guest->descripcion,
                    ] : null,
                    'user' => $log->user ? [
                        'id' => $log->user->id,
                        'name' => $log->user->name,
                    ] : null,
                ];
            });

        return Inertia::render('Events/Raffle/Logs', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
                'event_date' => $event->event_date->format('d/m/Y'),
            ],
            'logs' => $logs,
            'total' => $logs->count(),
        ]);
    }

    /**
     * Export all raffle logs to CSV (matching what's shown in the web table)
     */
    public function exportWinners(Event $event)
    {
        $this->authorize('view', $event);

        // Obtener todos los logs del evento (igual que en logsPage)
        $logs = RaffleLog::where('event_id', $event->id)
            ->with(['prize', 'guest', 'user'])
            ->orderBy('created_at', 'desc')
            ->get();
        $prizeNames = $this->raffleLogPrizeNames($event, $logs);

        $logs = $logs
            ->map(function ($log) use ($prizeNames) {
                return [
                    'id' => $log->id,
                    'raffle_type' => $log->raffle_type,
                    'confirmed' => $log->confirmed,
                    'created_at' => $log->created_at->format('Y-m-d H:i:s'),
                    'prize' => $log->prize ? [
                        'id' => $log->prize->id,
                        'name' => $prizeNames[$log->id],
                    ] : null,
                    'guest' => $log->guest ? [
                        'id' => $log->guest->id,
                        'name' => $log->guest->full_name,
                        'employee_number' => $log->guest->numero_empleado,
                        'compania' => $log->guest->compania,
                        'categoria_rifa' => $log->guest->categoria_rifa,
                        'descripcion' => $log->guest->descripcion,
                    ] : null,
                ];
            });

        // Headers del CSV (matching the table columns)
        $headers = [
            'TipoRifa',
            'NumEmpleado',
            'NombreEmpleado',
            'Empresa',
            'Categoria',
            'Descripcion',
            'Premio',
            'Estado',
            'FechaHora'
        ];

        $csvContent = $this->csvEscape($headers) . "\n";

        // Agregar datos de cada log
        foreach ($logs as $log) {
            $guest = $log['guest'];
            $prize = $log['prize'];
            
            $raffleType = $log['raffle_type'] === 'public' ? 'Pública' : 'General';
            $estado = $log['confirmed'] ? 'Ganador' : 'Reemplazado';
            
            $row = [
                $raffleType,
                $guest ? $guest['employee_number'] : 'N/A',
                $guest ? $guest['name'] : 'N/A',
                $guest ? $guest['compania'] : 'N/A',
                $guest ? $guest['categoria_rifa'] : 'N/A',
                $guest ? $guest['descripcion'] : 'N/A',
                $prize ? $prize['name'] : 'N/A',
                $estado,
                $log['created_at']
            ];

            $csvContent .= $this->csvEscape($row) . "\n";
        }

        $filename = "logs_rifa_{$event->id}_" . date('Y-m-d_His') . ".csv";

        // Agregar BOM UTF-8 para que Excel reconozca correctamente el encoding
        $bom = "\xEF\xBB\xBF";
        $csvContent = $bom . $csvContent;

        return response($csvContent)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->header('Content-Transfer-Encoding', 'binary');
    }

    private function raffleLogPrizeNames(Event $event, Collection $logs): array
    {
        $generalLogs = $logs->where('raffle_type', 'general')->where('confirmed', true);
        $confirmedCounts = $generalLogs->countBy(fn ($log) => $log->prize_id.':'.$log->guest_id);
        $entries = RaffleEntry::where('event_id', $event->id)
            ->where('status', 'won')
            ->whereIn('prize_id', $generalLogs->pluck('prize_id')->unique())
            ->whereIn('guest_id', $generalLogs->pluck('guest_id')->unique())
            ->with('generalRafflePrize')
            ->get()
            ->groupBy(fn ($entry) => $entry->prize_id.':'.$entry->guest_id);

        return $logs->mapWithKeys(function ($log) use ($entries, $confirmedCounts) {
            if ($log->raffle_type !== 'general') {
                return [$log->id => $log->prize?->name];
            }

            $key = $log->prize_id.':'.$log->guest_id;
            $matches = $entries->get($key, collect());
            if (!$log->confirmed || $confirmedCounts->get($key, 0) !== 1 || $matches->count() !== 1) {
                return [$log->id => 'No disponible'];
            }

            $entry = $matches->first();

            return [$log->id => $entry->generalRafflePrize?->name ?? 'Sin premio asignado'];
        })->all();
    }

    /**
     * Escapar valores para CSV
     */
    private function csvEscape(array $values): string
    {
        $escaped = array_map(function($value) {
            // Convertir null a string vacío
            if ($value === null) {
                return '';
            }
            
            // Convertir a string
            $value = (string) $value;
            
            // Si el valor contiene comas, comillas o saltos de línea, encerrarlo en comillas
            if (strpos($value, ',') !== false || 
                strpos($value, '"') !== false || 
                strpos($value, "\n") !== false ||
                strpos($value, "\r") !== false) {
                // Escapar comillas dobles duplicándolas
                $value = str_replace('"', '""', $value);
                return '"' . $value . '"';
            }
            
            return $value;
        }, $values);

        return implode(',', $escaped);
    }

}