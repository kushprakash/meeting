<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\JoinRequested;
use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Meeting;
use App\Models\MeetingParticipant;
use App\Models\Passbook;
use App\Services\LiveKitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeetingJoinController extends Controller
{
    protected LiveKitService $liveKitService;

    public function __construct(LiveKitService $liveKitService)
    {
        $this->liveKitService = $liveKitService;
    }

    /**
     * Join API enforcing 12 security validation checks (PRD 24.7)
     * POST /api/v1/meetings/{uuid}/join
     */
    public function join(Request $request, string $uuid): JsonResponse
    {
        // Check 4: User authenticated?
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'status' => 'error',
                'code' => 'UNAUTHENTICATED',
                'message' => 'User authentication is required to join meetings.',
            ], 401);
        }

        // Check 1: Meeting exists?
        $meeting = Meeting::where('uuid', $uuid)->first();
        if (! $meeting) {
            return response()->json([
                'status' => 'error',
                'code' => 'MEETING_NOT_FOUND',
                'message' => 'Meeting does not exist.',
            ], 404);
        }

        // Check 10 & Special Case: Is Host? (Host can ALWAYS join their own meeting directly with 0 payment!)
        $isHost = $meeting->isHost($user);
        if ($isHost) {
            if ($meeting->status !== 'active') {
                $meeting->update(['status' => 'active']);
            }

            MeetingParticipant::updateOrCreate(
                [
                    'meeting_id' => $meeting->id,
                    'user_id' => $user->id,
                ],
                [
                    'email' => strtolower($user->email),
                    'role' => 'host',
                    'status' => 'joined',
                    'joined_at' => now(),
                    'left_at' => null,
                ]
            );

            // Notify all users that host has connected and meeting has started
            AppNotification::create([
                'user_id' => null, // Global notification
                'title' => 'Meeting Started: '.$meeting->title,
                'message' => 'Host '.$user->name.' has connected. Join now!',
                'type' => 'meeting_started',
                'meeting_uuid' => $meeting->uuid,
            ]);

            // Host gets direct token
            $token = $this->liveKitService->generateToken($meeting, $user, 'host');

            return response()->json([
                'status' => 'success',
                'message' => 'Welcome Host! Access granted.',
                'data' => [
                    'access' => 'granted',
                    'role' => 'host',
                    'token' => $token,
                    'livekit_host' => $this->liveKitService->getHostUrl(),
                    'room' => $meeting->uuid,
                    'meeting' => $meeting,
                ],
            ]);
        }

        // Rule Check: First time ONLY Host can join to start meeting!
        // No participant can enter or pay before the host actually enters the meeting room.
        $isHostJoined = MeetingParticipant::where('meeting_id', $meeting->id)
            ->where('role', 'host')
            ->where('status', 'joined')
            ->whereNull('left_at')
            ->exists();

        if (! $isHostJoined) {
            return response()->json([
                'status' => 'error',
                'code' => 'MEETING_NOT_STARTED',
                'message' => 'Meeting Not Started. Please wait to Start Meeting',
            ], 400);
        }

        // Retrieve existing participant record for this user & meeting if exists
        $participant = MeetingParticipant::where('meeting_id', $meeting->id)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhere('email', strtolower($user->email));
            })->first();

        // Check Meeting Price & Debit Wallet for Participant
        $meetingPrice = (float) ($meeting->price ?? 0.0);

        // Check if user has already paid for this meeting via Passbook or Participant record
        $hasPaidPassbook = Passbook::where('user_id', $user->id)
            ->where('type', 'DR')
            ->where('details', 'LIKE', '%Meeting Entry Fee:%'.$meeting->title.'%')
            ->exists();

        $alreadyPaid = $hasPaidPassbook || ($participant && (
            $participant->joined_at !== null ||
            in_array($participant->status, ['joined', 'approved', 'left'])
        ));

        if ($meetingPrice > 0 && ! $alreadyPaid) {
            // Get user current balance from last passbook row
            $lastPassbook = Passbook::where('user_id', $user->id)->latest('id')->first();
            $preBalance = $lastPassbook ? (float) $lastPassbook->balance : 0.00;

            if ($preBalance < $meetingPrice) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'INSUFFICIENT_FUNDS',
                    'message' => 'Insufficient wallet balance (₹'.number_format($preBalance, 2).'). Meeting fee is ₹'.number_format($meetingPrice, 2).'. Please add money to your wallet to join.',
                    'data' => [
                        'required_amount' => $meetingPrice,
                        'current_balance' => $preBalance,
                    ],
                ], 400);
            }

            $newBalance = $preBalance - $meetingPrice;

            // Create DR Passbook Record
            Passbook::create([
                'user_id' => $user->id,
                'details' => 'Meeting Entry Fee: '.$meeting->title,
                'type' => 'DR',
                'pre_balance' => $preBalance,
                'amount' => $meetingPrice,
                'balance' => $newBalance,
            ]);
        }

        // Special Case: Pre-invited Email User Direct Join Bypass!
        if ($participant && $participant->status === 'invited') {
            $participant->update([
                'user_id' => $user->id,
                'status' => 'joined',
                'joined_at' => now(),
                'left_at' => null,
            ]);

            $token = $this->liveKitService->generateToken($meeting, $user, $participant->role);

            return response()->json([
                'status' => 'success',
                'message' => 'Pre-invited guest verified! Direct access granted.',
                'data' => [
                    'access' => 'granted',
                    'role' => $participant->role,
                    'token' => $token,
                    'livekit_host' => $this->liveKitService->getHostUrl(),
                    'room' => $meeting->uuid,
                    'meeting' => $meeting,
                ],
            ]);
        }

        // Check 5 & 6: Private Meeting & Email Invite check
        if ($meeting->isPrivate()) {
            if (! $participant || ! in_array($participant->status, ['approved', 'joined'])) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'ACCESS_DENIED',
                    'message' => 'Access Denied: You are not invited to this private meeting.',
                ], 403);
            }
        }

        // Check 7 & 8: Public Meeting & Approval Required Check
        if ($meeting->isPublic() && $meeting->approval_required) {
            // Check if user has ALREADY been approved by host (or approved_at set)
            $isApprovedPreviously = $participant && (
                $participant->approved_at !== null ||
                $participant->approved_by !== null ||
                in_array($participant->status, ['approved', 'joined', 'left'])
            );

            if (! $isApprovedPreviously) {
                // If host already rejected this participant, return 403 JOIN_REJECTED!
                if ($participant && $participant->status === 'rejected') {
                    return response()->json([
                        'status' => 'error',
                        'code' => 'JOIN_REJECTED',
                        'message' => 'Host rejected your request to join this meeting.',
                    ], 403);
                }

                // If participant doesn't exist, create a pending join request
                if (! $participant) {
                    $participant = MeetingParticipant::create([
                        'meeting_id' => $meeting->id,
                        'user_id' => $user->id,
                        'email' => strtolower($user->email),
                        'role' => 'participant',
                        'status' => 'pending',
                    ]);
                } elseif ($participant->status !== 'pending') {
                    $participant->update([
                        'user_id' => $user->id,
                        'status' => 'pending',
                    ]);
                }

                // Dispatch realtime event to host
                JoinRequested::dispatch($participant);

                return response()->json([
                    'status' => 'pending',
                    'code' => 'WAITING_FOR_HOST_APPROVAL',
                    'message' => 'Join request sent. Waiting for host approval...',
                    'data' => [
                        'participant_id' => $participant->id,
                        'status' => 'pending',
                    ],
                ], 202); // 202 Accepted (Waiting)
            }
        }

        // Check 11: Meeting capacity available?
        if ($meeting->max_participants) {
            $activeCount = MeetingParticipant::where('meeting_id', $meeting->id)
                ->whereIn('status', ['joined', 'approved'])
                ->count();

            if ($activeCount >= $meeting->max_participants) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'MEETING_FULL',
                    'message' => 'Meeting capacity has been reached.',
                ], 400);
            }
        }

        // Check 12: LiveKit Token Generation Valid
        // Update participant status to joined/approved if not already
        if (! $participant) {
            $participant = MeetingParticipant::create([
                'meeting_id' => $meeting->id,
                'user_id' => $user->id,
                'email' => strtolower($user->email),
                'role' => 'participant',
                'status' => 'approved',
                'approved_at' => now(),
            ]);
        } elseif ($participant->status !== 'joined') {
            $participant->update([
                'status' => 'joined',
                'joined_at' => now(),
                'left_at' => null,
            ]);
        }

        $token = $this->liveKitService->generateToken($meeting, $user, $participant->role);

        return response()->json([
            'status' => 'success',
            'message' => 'Access granted. LiveKit token generated successfully.',
            'data' => [
                'access' => 'granted',
                'role' => $participant->role,
                'token' => $token,
                'livekit_host' => $this->liveKitService->getHostUrl(),
                'room' => $meeting->uuid,
                'meeting' => $meeting,
            ],
        ]);
    }

    /**
     * Leave meeting (Participant quits room)
     * POST /api/v1/meetings/{uuid}/leave
     */
    public function leave(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $emailInput = $request->input('email');
        $meeting = Meeting::where('uuid', $uuid)->first();

        if ($meeting) {
            $query = MeetingParticipant::where('meeting_id', $meeting->id);
            if ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                        ->orWhere('email', strtolower($user->email));
                });
            } elseif ($emailInput) {
                $query->where('email', strtolower(trim($emailInput)));
            }

            $participant = $query->first();

            if ($participant && ! in_array($participant->status, ['blocked', 'removed'])) {
                $participant->update([
                    'status' => 'left',
                    'left_at' => now(),
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Left meeting room successfully',
        ]);
    }
}
