<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Submission;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function index()
    {
        // إحصائيات نماذج الأدمن الحالي فقط
        $forms = Form::ownedBy(Auth::id());

        $totalForms = (clone $forms)->count();
        $activeForms = (clone $forms)->where('status', 'published')->count();
        $totalSubmissions = Submission::whereIn('form_id', (clone $forms)->select('id'))->count();

        return view('admin.dashboard', compact('totalForms', 'activeForms', 'totalSubmissions'));
    }
}
