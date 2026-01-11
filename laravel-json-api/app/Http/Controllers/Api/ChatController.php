<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatRoom;
use App\Models\ChatMessage;
use App\Services\GeminiChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ChatController extends Controller
{
    const MAX_ACTIVE_CHATS = 3;

    // User: Buat room baru atau ambil existing room
    public function createOrGetRoom(Request $request)
    {
        $request->validate([
            'visitor_name' => 'required|string',
            'visitor_email' => 'nullable|email',
            'visitor_phone' => 'nullable|string'
        ]);

        // Cek rate limiting - user tidak boleh membuat lebih dari 3 chat dalam 10 menit
        $recentChats = ChatRoom::where('visitor_email', $request->visitor_email)
            ->where('created_at', '>', now()->subMinutes(10))
            ->count();
            
        if ($recentChats >= 3) {
            return response()->json([
                'success' => false,
                'message' => 'Anda telah membuat terlalu banyak permintaan chat. Mohon tunggu beberapa saat sebelum mencoba lagi.'
            ], 429);
        }

        // Hitung jumlah chat yang sedang aktif
        $activeCount = ChatRoom::where('status', 'active')->count();
        
        // Tentukan status: active atau queued
        $status = $activeCount < self::MAX_ACTIVE_CHATS ? 'active' : 'queued';
        
        // Jika queued, hitung posisi antrian
        $queuePosition = null;
        if ($status === 'queued') {
            $queuePosition = ChatRoom::where('status', 'queued')->count() + 1;
        }

        $room = ChatRoom::create([
            'visitor_name' => $request->visitor_name,
            'visitor_email' => $request->visitor_email,
            'visitor_phone' => $request->visitor_phone,
            'status' => $status,
            'queue_position' => $queuePosition,
            'last_message_at' => now()
        ]);

        return response()->json([
            'success' => true, 
            'data' => $room,
            'message' => $status === 'queued' 
                ? "Anda berada di antrian posisi ke-{$queuePosition}. Admin akan segera membalas Anda." 
                : "Chat dimulai. Admin akan segera membalas Anda."
        ]);
    }

    // User: Kirim pesan
    public function sendMessage(Request $request)
    {
        $request->validate([
            'room_id' => 'required|exists:chat_rooms,id',
            'message' => 'required|string',
            'sender_type' => 'required|in:user,admin,ai'
        ]);

        // Cek status room - user tidak bisa kirim pesan jika chat sudah ditutup
        $room = ChatRoom::findOrFail($request->room_id);
        if ($room->status === 'closed' && $request->sender_type === 'user') {
            return response()->json([
                'success' => false,
                'message' => 'Chat telah ditutup oleh admin. Anda tidak dapat mengirim pesan lagi.'
            ], 403);
        }

        $message = ChatMessage::create([
            'chat_room_id' => $request->room_id,
            'sender_type' => $request->sender_type,
            'message' => $request->message
        ]);

        // Update last message time
        ChatRoom::find($request->room_id)->update([
            'last_message_at' => now(),
            'is_read' => $request->sender_type === 'user' ? false : true
        ]);

        if ($request->sender_type === 'user') {
            try {
                $room = ChatRoom::find($request->room_id);

                if ($room && $room->status === 'active') {
                    $roomLock = Cache::lock('gemini_room_' . $room->id, 20);
                    if ($roomLock->get()) {
                        $slotLock = $this->acquireAiSlotLock();
                        if ($slotLock) {
                            try {
                                $gemini = app(GeminiChatService::class);

                                $reply = $gemini->shouldRefuseForPrivacy($request->message)
                                    ? $gemini->refusalMessage()
                                    : $gemini->generateReply($request->message);

                                ChatMessage::create([
                                    'chat_room_id' => $room->id,
                                    'sender_type' => 'ai',
                                    'message' => $reply,
                                ]);

                                $room->update([
                                    'last_message_at' => now(),
                                ]);
                            } finally {
                                $slotLock->release();
                                $roomLock->release();
                            }
                        } else {
                            $roomLock->release();
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Gemini auto-reply failed', [
                    'room_id' => $request->room_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['success' => true, 'data' => $message], 201);
    }

    private function acquireAiSlotLock()
    {
        for ($i = 1; $i <= 3; $i++) {
            $lock = Cache::lock('gemini_slot_' . $i, 20);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    // User & Admin: Ambil pesan di room
    public function getMessages($roomId)
    {
        $messages = ChatMessage::where('chat_room_id', $roomId)
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json(['success' => true, 'data' => $messages]);
    }

    // Admin: List semua chat rooms
    public function getRooms()
    {
        $rooms = ChatRoom::with('latestMessage')
            ->orderBy('last_message_at', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $rooms]);
    }

    // Admin: Mark room as read
    public function markAsRead($roomId)
    {
        $room = ChatRoom::findOrFail($roomId);
        $room->update(['is_read' => true]);

        // Mark all messages as read
        ChatMessage::where('chat_room_id', $roomId)
            ->where('sender_type', 'user')
            ->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }

    // Admin: Delete room
    public function deleteRoom($roomId)
    {
        $room = ChatRoom::findOrFail($roomId);
        $wasActive = $room->status === 'active';
        
        $room->delete();
        
        // Jika yang dihapus adalah chat aktif, aktifkan chat dari queue
        if ($wasActive) {
            $this->activateNextInQueue();
        }
        
        return response()->json(['success' => true]);
    }

    // Get unread count for admin badge
    public function getUnreadCount()
    {
        $count = ChatRoom::where('is_read', false)->count();
        return response()->json(['success' => true, 'count' => $count]);
    }

    // Admin: Close chat (tutup chat tapi tidak hapus)
    public function closeChat($roomId)
    {
        $room = ChatRoom::findOrFail($roomId);
        $room->update(['status' => 'closed']);
        
        // Aktifkan chat berikutnya dari queue
        $this->activateNextInQueue();
        
        return response()->json(['success' => true, 'message' => 'Chat ditutup']);
    }

    // Helper: Aktifkan chat berikutnya dari antrian
    private function activateNextInQueue()
    {
        $nextInQueue = ChatRoom::where('status', 'queued')
            ->orderBy('queue_position', 'asc')
            ->first();

        if ($nextInQueue) {
            $nextInQueue->update([
                'status' => 'active',
                'queue_position' => null
            ]);

            // Update posisi antrian lainnya
            ChatRoom::where('status', 'queued')
                ->where('queue_position', '>', $nextInQueue->queue_position)
                ->decrement('queue_position');
        }
    }

    // Get queue status for user
    public function getQueueStatus($roomId)
    {
        $room = ChatRoom::findOrFail($roomId);
        
        return response()->json([
            'success' => true,
            'data' => [
                'status' => $room->status,
                'queue_position' => $room->queue_position,
                'active_chats' => ChatRoom::where('status', 'active')->count(),
                'queued_chats' => ChatRoom::where('status', 'queued')->count()
            ]
        ]);
    }
}
