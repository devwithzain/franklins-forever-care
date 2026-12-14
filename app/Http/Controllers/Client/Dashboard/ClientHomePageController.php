<?php

namespace App\Http\Controllers\Client\Dashboard;

use App\Models\User;
use App\Models\ClientRequest;
use App\Models\Client;
use App\Models\ServiceBooking;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ClientHomePageController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $clientRecord = Client::with('agent')->where('user_id', $user->id)->first();

        $requests = ClientRequest::where('client_id', $clientRecord->id ?? 0)->latest()->take(5)->get();
        $bookings = ServiceBooking::with('service')->where('user_id', $user->id)->latest()->take(5)->get();

        $stats = [
            'total_requests' => ClientRequest::where('client_id', $clientRecord->id ?? 0)->count(),
            'total_bookings' => ServiceBooking::where('user_id', $user->id)->count(),
            'active_plan' => ServiceBooking::with('service')->where('user_id', $user->id)->where('status', 'confirmed')->first(),
        ];

        return view('client.dashboard.container.home.dashboard', [
            'title' => 'Client Dashboard - Franklin\'s Forever Care',
            'user' => $user,
            'clientRecord' => $clientRecord,
            'requests' => $requests,
            'bookings' => $bookings,
            'stats' => $stats,
        ]);
    }

    public function requests()
    {
        $user = Auth::user();

        $clientRecord = Client::where('user_id', $user->id)->first();

        $data = ClientRequest::where('client_id', $clientRecord->id ?? 0)
            ->latest()
            ->paginate(10);

        $stats = [
            'total_requests' => ClientRequest::where(
                'client_id',
                $clientRecord->id ?? 0
            )->count(),
        ];

        return view(
            'client.dashboard.container.requests.index',
            compact('data', 'stats')
        );
    }

    public function carePlan()
    {
        $user = Auth::user();
        $clientRecord = Client::with('agent')->where('user_id', $user->id)->first();
        $activeBookings = ServiceBooking::with('service')
            ->where('user_id', $user->id)
            ->where('status', 'confirmed')
            ->latest()
            ->get();

        return view('client.dashboard.container.care-plan.index', compact('clientRecord', 'activeBookings'));
    }

    public function schedule()
    {
        $user = Auth::user();
        $upcomingBookings = ServiceBooking::with(['service', 'agent'])
            ->where('user_id', $user->id)
            ->whereDate('booking_date', '>=', now())
            ->orderBy('booking_date', 'asc')
            ->get();

        return view('client.dashboard.container.schedule.index', compact('upcomingBookings'));
    }

    public function visits()
    {
        $user = Auth::user();
        $clientRecord = Client::where('user_id', $user->id)->first();

        if (!$clientRecord) {
            $visits = collect([]);
            $reports = collect([]);
            return view('client.dashboard.container.visits.index', compact('visits', 'reports'));
        }

        // Fetch attendance records that have check_out completed, showing PCA Agent details
        $visits = \App\Models\Attendance::with(['employee.user', 'serviceBooking.service'])
            ->where('client_id', $clientRecord->id)
            ->whereNotNull('check_out')
            ->orderBy('check_in', 'desc')
            ->get();

        // Also fetch OutdoorActivity records which contain the detailed reports
        // Since outdoor activities are tied to the client and PCA, we can match them by employee_id and date if needed,
        // but it's simpler to pass them and look them up, or just eager load them if relations exist.
        // For now, we will fetch outdoor activities associated with the client to attach the reports to the view.
        $reports = \App\Models\OutdoorActivity::where('client_id', $clientRecord->id)
            ->where('status', 'Completed')
            ->get()
            ->groupBy(function($report) {
                // Group by date and employee to match with attendance logs
                return $report->start_time->format('Y-m-d') . '_' . $report->employee_id;
            });

        return view('client.dashboard.container.visits.index', compact('visits', 'reports'));
    }

    public function notifications()
    {
        $broadcasts = \App\Models\Broadcast::with('sender')->latest()->paginate(10);
        $notifications = Auth::user()->notifications()->latest()->paginate(10);
        return view('client.dashboard.container.notifications.index', compact('broadcasts', 'notifications'));
    }

    public function setting()
    {
        $user = Auth::user();
        $sessions = DB::table('sessions')
            ->where('user_id', $user->id)
            ->get()
            ->map(function ($session) {
                return (object) [
                    'id' => $session->id,
                    'ip_address' => $session->ip_address,
                    'user_agent' => $session->user_agent,
                    'last_activity' => \Carbon\Carbon::createFromTimestamp($session->last_activity)->diffForHumans(),
                    'is_current_device' => $session->id === request()->session()->getId(),
                ];
            });

        return view('client.dashboard.container.setting.listings', [
            'user' => $user,
            'sessions' => $sessions,
            'title' => 'Settings - Franklin\'s Forever Care'
        ]);
    }

    public function updateSetting(Request $request, $id)
    {
        try {
            $user = User::findOrFail($id);
            if ($user->id !== Auth::id()) {
                abort(403);
            }

            $validatedData = $request->validate([
                'name' => 'nullable|string|max:255',
                'email' => 'nullable|email|unique:users,email,' . $user->id,
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
                'current_password' => 'required_with:password|string|nullable',
                'password' => ['nullable', 'confirmed', 'min:8'],
                'two_factor_enabled' => 'nullable|boolean',
            ]);

            if (($request->filled('email') && $request->email !== $user->email) || $request->boolean('two_factor_enabled') !== (bool) $user->two_factor_enabled || $request->filled('password')) {
                if (!\Illuminate\Support\Facades\Hash::check((string) $request->input('current_password'), $user->password)) {
                    return back()->withErrors(['current_password' => 'Current password is required for security changes.']);
                }
            }

            if ($request->has('name')) {
                $user->name = $validatedData['name'];
            }

            if ($request->has('email') && $request->email !== $user->email) {
                $user->email = $validatedData['email'];
                $user->email_verified_at = null;
            }

            $user->two_factor_enabled = $request->boolean('two_factor_enabled');

            if ($request->hasFile('image')) {
                $storage = Storage::disk('public');
                if ($user->image && $storage->exists($user->image)) {
                    $storage->delete($user->image);
                }
                $imageName = 'profile/' . Str::random(32) . "." . $request->image->getClientOriginalExtension();
                $storage->put($imageName, file_get_contents($request->image->getRealPath()));
                $user->image = $imageName;
            }

            if (!empty($validatedData['password'])) {
                if (!isset($validatedData['current_password']) || !Hash::check($validatedData['current_password'], $user->password)) {
                    return back()->withErrors(['current_password' => 'Current password is incorrect']);
                }
                $user->password = Hash::make($validatedData['password']);
            }

            $user->save();
            return redirect()->back()->with('success', 'Settings updated successfully!');
        } catch (\Exception $e) {
            report($e);
            return redirect()->back()->with('error', 'Unable to update settings.');
        }
    }

    public function logoutSession($id)
    {
        DB::table('sessions')->where('id', $id)->where('user_id', Auth::id())->delete();
        return back()->with('success', 'Session terminated successfully.');
    }

    public function pcaAgent()
    {
        $user = Auth::user();
        $clientRecord = Client::with('agent.employee')->where('user_id', $user->id)->first();

        return view('client.dashboard.container.pca-agent.index', compact('clientRecord'));
    }

    public function rateAgent(Request $request, \App\Models\Employee $employee)
    {
        $user = Auth::user();
        $clientRecord = Client::where('user_id', $user->id)->first();

        if (!$clientRecord || $clientRecord->agent_id !== $employee->user_id) {
            abort(403, 'Unauthorized access.');
        }

        $validatedData = $request->validate([
            'rating' => 'required|numeric|min:1|max:5',
        ]);

        $employee->update([
            'rating' => $validatedData['rating'],
        ]);

        return redirect()->back()->with('success', 'Thank you! Your rating for your Personal Care Agent has been submitted.');
    }

    public function storeRequest(Request $request)
    {
        $user = Auth::user();
        $clientRecord = Client::where('user_id', $user->id)->first();
        if (!$clientRecord) {
            return redirect()->back()->with('error', 'Client record not found.');
        }

        $validatedData = $request->validate([
            'type' => 'required|string|in:Change Agent,Outdoor Access,Cancellations,General Support',
            'priority' => 'required|string|in:Low,Medium,High',
            'description' => 'required|string|min:10',
        ]);

        $customId = 'REQ-' . strtoupper(Str::random(8));

        ClientRequest::create([
            'client_id' => $clientRecord->id,
            'request_custom_id' => $customId,
            'type' => $validatedData['type'],
            'priority' => $validatedData['priority'],
            'description' => $validatedData['description'],
            'status' => 'Pending',
        ]);

        return redirect()->route('client.requests.index', ['tab' => 'requests'])->with('success', 'Support request submitted successfully!');
    }

    public function complaints()
    {
        $user = Auth::user();
        $clientRecord = Client::where('user_id', $user->id)->first();
        
        $complaints = \App\Models\Complaint::with('employee')->where('client_id', $clientRecord->id ?? 0)
            ->latest()
            ->paginate(10);

        // Get past/current employees assigned to the client via bookings
        $associatedEmployees = \App\Models\User::where('role', 'employee')
            ->whereHas('assignedBookings', function($query) use ($user) {
                $query->where('user_id', $user->id);
            })->get();

        return view('client.dashboard.container.complaints.index', compact('complaints', 'associatedEmployees', 'clientRecord'));
    }

    public function storeComplaint(Request $request)
    {
        $user = Auth::user();
        $clientRecord = Client::where('user_id', $user->id)->first();
        if (!$clientRecord) {
            return redirect()->back()->with('error', 'Client record not found.');
        }

        $validatedData = $request->validate([
            'subject' => 'required|string|max:255',
            'priority' => 'required|string|in:Low,Medium,High',
            'description' => 'required|string|min:10',
            'employee_id' => 'nullable|exists:users,id',
        ]);

        $complaint = \App\Models\Complaint::create([
            'client_id' => $clientRecord->id,
            'employee_id' => $validatedData['employee_id'] ?? null,
            'subject' => $validatedData['subject'],
            'priority' => $validatedData['priority'],
            'description' => $validatedData['description'],
            'status' => 'Pending',
        ]);

        // Notify admins about the new complaint
        $admins = \App\Models\User::where('role', 'admin')->get();
        $notification = new \App\Notifications\SystemNotification(
            'New Client Complaint',
            "{$user->name} has submitted a new complaint.",
            'complaint',
            [
                'complaint_id' => $complaint->id,
                'client_name' => $user->name,
                'subject' => $complaint->subject,
                'priority' => $complaint->priority,
                'involves_employee' => !is_null($complaint->employee_id)
            ]
        );
        foreach ($admins as $admin) {
            $admin->notify($notification);
        }

        return redirect()->route('client.complaints.index')->with('success', 'Complaint registered successfully! Our care team will review this shortly.');
    }
}
