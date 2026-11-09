<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierStatusLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AgentController extends Controller
{
    public function index(): JsonResponse
    {
        $agents = User::where('role', UserRole::Agent->value)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        return response()->json([
            'data' => $agents->map(fn ($a) => $this->format($a))->values(),
        ]);
    }

    /** EF14: إضافة عون */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'email'      => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone'      => ['nullable', 'regex:/^0[5-7][0-9]{8}$/'],
            'password'   => ['required', 'string', 'min:8'],
        ], [
            'email.unique' => 'هذا البريد مستعمل مسبقًا.',
            'phone.regex'  => 'رقم الهاتف غير صالح.',
        ]);

        $agent = new User($data);
        $agent->role = UserRole::Agent;
        $agent->save();

        return response()->json(['data' => $this->format($agent)], 201);
    }

    /** EF14: تجميد حساب عون أو إعادة تفعيله */
    public function update(Request $request, User $agent): JsonResponse
    {
        abort_unless($agent->role === UserRole::Agent, 404);

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $agent->update(['is_active' => $data['is_active']]);

        if (! $agent->is_active) {
            $agent->tokens()->delete(); // طرده من أي جلسة مفتوحة
        }

        return response()->json(['data' => $this->format($agent)]);
    }

    /**
     * إعادة تعيين كلمة مرور عون. كلمات المرور مشفّرة ولا يمكن استرجاعها،
     * لذا يضع المدير كلمة جديدة ويسلّمها للعون، ويُخرَج العون من جلساته المفتوحة.
     */
    public function resetPassword(Request $request, User $agent): JsonResponse
    {
        abort_unless($agent->role === UserRole::Agent, 404);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        $agent->password = $data['password'];
        $agent->save();
        $agent->tokens()->delete();

        return response()->json(['message' => 'تم تعيين كلمة مرور جديدة للعون.']);
    }

    /**
     * حذف حساب عون مجمَّد نهائيًا.
     * لا يُحذف عون له أثر عمل (استقبال أو تغيير حالة أو مراجعة)، لأن الحذف يجعل الأعمدة changed_by
     * وchecked_in_by وreviewed_by فارغة فيضيع من تصرّف في كل ملف، وهذا أثر تدقيق يهم الإدارة.
     * يبقى التجميد هو الخيار لمن عمل في النظام.
     */
    public function destroy(User $agent): JsonResponse
    {
        abort_unless($agent->role === UserRole::Agent, 404);

        if ($agent->is_active) {
            throw ValidationException::withMessages([
                'agent' => ['جمّد الحساب أولًا قبل حذفه.'],
            ]);
        }

        $hasHistory = Appointment::where('checked_in_by', $agent->id)->exists()
            || DossierStatusLog::where('changed_by', $agent->id)->exists()
            || Dossier::where('reviewed_by', $agent->id)->exists();

        if ($hasHistory) {
            throw ValidationException::withMessages([
                'agent' => ['لا يمكن حذف عون له أثر عمل في الملفات (استقبال أو مراجعة أو تغيير حالة) حفاظًا على سجل التدقيق. اكتفِ بالتجميد.'],
            ]);
        }

        $agent->tokens()->delete();
        $agent->notifications()->delete();
        $agent->delete();

        return response()->json(['message' => 'تم حذف حساب العون نهائيًا.']);
    }

    private function format(User $agent): array
    {
        return [
            'id'         => $agent->id,
            'first_name' => $agent->first_name,
            'last_name'  => $agent->last_name,
            'email'      => $agent->email,
            'phone'      => $agent->phone,
            'is_active'  => (bool) $agent->is_active,
        ];
    }
}