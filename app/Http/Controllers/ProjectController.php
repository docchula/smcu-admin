<?php

namespace App\Http\Controllers;

use App\Helper;
use App\Models\Activity;
use App\Models\Department;
use App\Models\Project;
use App\Models\ProjectParticipant;
use App\Models\User;
use App\ProjectClosureStatus;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use IntlDateFormatter;
use OpenPsa\Ranger\Ranger;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Exception;
use PhpOffice\PhpWord\Exception\CopyFileException;
use PhpOffice\PhpWord\Exception\CreateTemporaryFileException;
use PhpOffice\PhpWord\TemplateProcessor;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use VestaClient;

class ProjectController extends Controller {
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response {
        $keyword = $request->input('search');

        return Inertia::render('ProjectIndex', [
            'list' => Project::searchQuery($keyword)->addSelect(['sdgs'])->orderByDesc('year')->orderByDesc('number')
                ->with([
                'documents' => function ($query) {
                    $query->select('id', 'tag', 'project_id');
                    $query->whereNotNull('tag');
                },
            ])->paginate(15)->withQueryString(),
            'keyword' => $keyword,
            'is_admin' => $request->user()->can('admin-action'),
            'is_faculty' => $request->user()->can('faculty-action'),
            'can_view_transcript' => $request->user()->can('view-transcript'),
            'can_download' => $request->user()->can('download-action'),
        ]);
    }

    /**
     * Columns available in the year-summary Excel export, keyed by request value.
     *
     * @var array<string, string>
     */
    public const YEAR_EXPORT_COLUMNS = [
        'number' => 'เลขที่',
        'name' => 'ชื่อ',
        'department' => 'ส่วนงาน',
        'period_start' => 'วันที่เริ่ม',
        'period_end' => 'วันที่สิ้นสุด',
        'advisor' => 'อาจารย์ที่ปรึกษา',
        'background' => 'หลักการและเหตุผล',
        'aims' => 'วัตถุประสงค์',
        'sdgs' => 'SDGs',
        'participants_count' => 'จำนวนผู้เกี่ยวข้อง',
        'approval_document' => 'เอกสารขออนุมัติ',
        'summary_document' => 'เอกสารสรุปผล',
    ];

    public function indexOfYear(Request $request): Response {
        $keyword = $request->input('search');

        return Inertia::render('ProjectYearIndex', [
            'list' => $this->yearSummaryProjects($keyword)->groupBy('department_id'),
            'keyword' => $keyword,
            'static_departments' => Department::optionList(),
            'export_columns' => self::YEAR_EXPORT_COLUMNS,
        ]);
    }

    /**
     * Download the projects shown on the year summary page as an Excel file, one row per project.
     */
    public function exportOfYear(Request $request): BinaryFileResponse {
        $validated = $this->validate($request, [
            'search' => 'nullable|string',
            'columns' => 'required|array|min:1',
            'columns.*' => ['string', Rule::in(array_keys(self::YEAR_EXPORT_COLUMNS))],
        ]);
        $columns = array_values(array_intersect(array_keys(self::YEAR_EXPORT_COLUMNS), $validated['columns']));

        $tmpPath = sys_get_temp_dir().'/project-year-export-'.Str::uuid().'.xlsx';
        $writer = SimpleExcelWriter::create($tmpPath)
            ->addHeader(array_map(fn(string $column) => self::YEAR_EXPORT_COLUMNS[$column], $columns));
        $textColumns = array_values(array_intersect(['background', 'aims'], $columns));
        foreach ($this->yearSummaryProjects($validated['search'] ?? null, $textColumns) as $project) {
            $writer->addRow(array_map(fn(string $column) => $this->yearExportCell($project, $column), $columns));
        }
        $writer->close();

        return response()->download($tmpPath, 'Projects '.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
    }

    /**
     * Projects listed on the year summary page, ordered by department.
     *
     * @param  list<string>  $extraColumns  Additional project columns to select, e.g. long text fields only needed for export.
     * @return Collection<int, Project>
     */
    private function yearSummaryProjects(?string $keyword, array $extraColumns = []): Collection {
        return Project::searchQuery($keyword)->addSelect(['advisor', 'sdgs', ...$extraColumns])->with([
            'documents' => function ($query) {
                $query->select('id', 'year', 'number', 'number_to', 'title', 'tag', 'project_id');
                $query->whereNotNull('tag');
            }
        ])->withCount('participants')->orderBy('department_id')->orderByDesc('id')->limit(500)->get();
    }

    private function yearExportCell(Project $project, string $column): string|int|null {
        $documentNumbers = fn(string $tag) => $project->documents->where('tag', $tag)
            ->map(fn($document) => $document->number.($document->number_to ? '-'.$document->number_to : '').'/'.$document->year)
            ->join(', ');

        return match ($column) {
            'number' => $project->getNumber(),
            'name' => $project->name,
            'department' => $project->department?->name,
            'period_start' => $project->period_start?->format('Y-m-d'),
            'period_end' => $project->period_end?->format('Y-m-d'),
            'advisor' => $project->advisor,
            'background' => $project->background,
            'aims' => $project->aims,
            'sdgs' => implode(', ', $project->sdgs ?? []),
            'participants_count' => $project->participants_count,
            'approval_document' => $documentNumbers('approval'),
            'summary_document' => $documentNumbers('summary'),
        };
    }

    public function indexBudget(Request $request): Response {
        $this->authorize('admin-action');
        $keyword = $request->input('search', Helper::termYear());

        return Inertia::render('ProjectYearBudget', [
            'list' => Project::searchQuery($keyword)->addSelect(['expense'])
                ->withCount('participants')
                ->orderBy('department_id')->orderByDesc('id')
                ->limit(500)->get()->groupBy('department_id'),
            'keyword' => $keyword,
            'static_departments' => Department::optionList(),
        ]);
    }

    public function indexAgenda(): Response
    {
        return Inertia::render('ProjectAgenda', [
            'list' => Project::query()
                ->select('id', 'year', 'number', 'name', 'department_id', 'created_at', 'period_start', 'period_end')
                ->with(['department'])
                ->with([
                    'documents' => function ($query) {
                        $query->select('id', 'tag', 'project_id');
                        $query->whereNotNull('tag');
                    },
                ])
                ->withCount('participants')
                ->orderBy('period_start')
                ->orderBy('period_end')
                ->whereBetween('period_start', [now()->subMonths(3), now()->addYear()])
                ->orWhereBetween('period_end', [now()->subMonths(3), now()->addYear()])
                ->get(),
        ]);
    }

    /**
     * Compare participants between selected projects, one row per student.
     */
    public function compareParticipants(Request $request): Response {
        $this->authorize('download-action');
        $validated = $this->validate($request, [
            'projects' => 'nullable|array|max:30',
            'projects.*' => 'integer',
        ]);
        $projectIds = array_values(array_unique($validated['projects'] ?? []));

        $projects = Project::query()
            ->select('id', 'year', 'number', 'name', 'period_start', 'period_end')
            ->whereIn('id', $projectIds)
            ->with([
                'participants' => function ($query) {
                    $query->select('id', 'user_id', 'project_id', 'project_type', 'type')->with('user:id,name,student_id');
                },
            ])
            ->orderBy('id')
            ->get();
        $latestProjectId = $projects->last()?->id;

        $students = $projects
            ->flatMap(fn(Project $project) => $project->participants->whereNotNull('user')->map(fn(ProjectParticipant $participant) => [
                'project_id' => $project->id,
                'type' => $participant->type,
                'user' => $participant->user,
            ]))
            ->groupBy(fn(array $row) => $row['user']->id)
            ->map(fn(Collection $rows) => [
                'id' => $rows->first()['user']->id,
                'name' => $rows->first()['user']->name,
                'student_id' => $rows->first()['user']->student_id,
                'participations' => $rows->sortBy(fn(array $row) => ProjectParticipant::TYPES_RANK[$row['type']] ?? 99)
                    ->unique('project_id')
                    ->mapWithKeys(fn(array $row) => [$row['project_id'] => $row['type']]),
            ])
            ->sortBy([
                fn(array $a, array $b) => (ProjectParticipant::TYPES_RANK[$a['participations'][$latestProjectId] ?? null] ?? 99)
                    <=> (ProjectParticipant::TYPES_RANK[$b['participations'][$latestProjectId] ?? null] ?? 99),
                ['student_id', 'asc'],
                ['name', 'asc'],
            ])
            ->values();

        return Inertia::render('ProjectCompareParticipants', [
            'projects' => $projects->map(fn(Project $project) => $project->setRelations([])),
            'students' => $students,
        ]);
    }

    public function search(string $keyword): JsonResponse {
        return response()->json(Project::searchQuery($keyword, ['objectives', 'expense'])->take(5)->get());
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): Response {
        return $this->edit($request, new Project([]));
    }

    /**
     * Store a newly created resource in storage.
     * @throws \Throwable
     */
    public function store(Request $request) {
        $this->validate($request, ['name' => 'required|unique:projects,name']);

        return $this->update($request, new Project());
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Project $project) {
        $canUpdateProject = $request->user()->can('update-project', $project);
        $project->can = [
            'update-project' => $canUpdateProject
        ];
        $project->load(['user', 'department', 'documents', 'participants', 'participants.user']);
        $project->user->makeHidden('id', 'student_id', 'profile_photo_url');
        $project->participants->transform(function (ProjectParticipant $participant) use ($canUpdateProject) {
            $participant->user?->makeHidden('id', 'profile_photo_url');
            if (!$canUpdateProject) {
                $participant->user?->makeHidden('student_id');
            }

            return $participant;
        });
        $project->closure_status = $project->getClosureStatus();
        $project->shouldBeClosed = (
            $canUpdateProject
            and $project->created_at->isBetween(now()->subYear(), now()->subWeeks(1))
            and $project->documents->isNotEmpty()
            and ($project->documents->where('tag', 'summary')->isEmpty() or (!$project->hasSubmittedClosure() and $project->canSubmitClosure()))
        );
        $project->shouldVerify = (
            $project->canVerify()
            and $project->participants->where('user_id', Auth::id())->where('type', '!=', 'attendee')->isNotEmpty()
            and ($project->closure_status != ProjectClosureStatus::REJECTED_AND_RESUBMIT)
        );

        // and !in_array($project->department_id, [32, 38, 39]);

        return Inertia::render('ProjectShow', [
            'item' => $project
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Project $project): Response {
        $this->authorize('update-project', $project);
        $project->organizers = $project->participants()->with('user')->where('type', 'organizer')->get()->map(function (ProjectParticipant $p) {
            return ['name' => $p->user->name, 'student_id' => $p->user->student_id];
        });
        $project->closure_status = $project->getClosureStatus();

        // Disable editing if closure is submitted, unless for faculty users
        abort_if(!in_array($project->closure_status,
                [ProjectClosureStatus::NOT_SUBMITTED, ProjectClosureStatus::REJECTED_AND_RESUBMIT]) and $request->user()->cannot('faculty-action'),
            403, 'Cannot edit after submitted closure.');

        return Inertia::render('ProjectCreate', [
            'item' => $project->castDateAsDateString(),
            'static_departments' => Department::optionList(),
            'static_advisors' => Project::advisorList(),
            'is_faculty' => Gate::allows('faculty-action'),
        ]);
    }

    /**
     * Update the specified resource in storage.
     * @throws Throwable
     */
    public function update(Request $request, Project $project) {
        $this->validate($request, [
            'name' => 'required|filled|string|min:5|max:255',
            'advisor' => 'required|filled|string|min:5|max:255',
            'type' => 'required|filled|string|max:20',
            'recurrence' => 'required|filled|string|max:20',
            'duration' => 'nullable|numeric|max:999|min:1',
            'estimated_attendees' => 'nullable|string|max:40',
            'period_start' => ['required', Rule::date()->after(today()->subYears(2))->before(today()->addYears(10))],
            'period_end' => ['required', Rule::date()->after(today()->subYears(2))->before(today()->addYears(10))],
            'department_id' => 'required|integer|min:1',
            'background' => 'required|string',
            'aims' => 'required|string',
            'outcomes' => 'nullable|string',
            'objectives' => 'required|array',
            'expense' => 'nullable|array',
            'expense.*.name' => 'required|string',
            'expense.*.type' => 'required|string',
            'expense.*.source' => 'required|string',
            'expense.*.amount' => 'required_without:expense.*.paid|nullable|numeric',
            'expense.*.paid' => 'nullable|numeric',
            'organizers' => 'required|array',
            'staff' => 'nullable|array',
            'attendees' => 'nullable|array',
            'sdgs' => 'nullable|array',
        ]);
        $this->authorize('update-project', $project);

        // Disable editing if closure is submitted, unless for faculty users
        abort_if(!in_array($project->getClosureStatus(),
                [ProjectClosureStatus::NOT_SUBMITTED, ProjectClosureStatus::REJECTED_AND_RESUBMIT]) and $request->user()->cannot('faculty-action'),
            403, 'Cannot edit after submitted closure.');

        // Faculty edits after the closure has been submitted are kept in the project history
        $isLogged = $project->exists && $project->hasSubmittedClosure() && $request->user()->can('faculty-action');
        $before = $isLogged ? $this->editableValues($project) : [];

        $project->fill($request->all());
        if (empty($project->user_id)) {
            $project->user_id = Auth::id();
        }
        if ($project->period_start->getTimezone()->toOffsetName() == '+00:00') {
            $project->period_start = $project->period_start->setTimezone('Asia/Bangkok');
            $project->period_end = $project->period_end->setTimezone('Asia/Bangkok');
        }
        if ($project->period_end < $project->period_start) {
            $project->fill(['period_start' => $project->period_end, 'period_end' => $project->period_start]);
        }
        if (!$project->id) {
            $project->year = $request->input('year', Helper::buddhistYear());
            $previousRecord = Project::latestOfYear($project->year);
            $project->number = $previousRecord ? ($previousRecord->number + 1) : 1;
        }
        $existingParticipants = $project->participants;
        // The change and its history entry are saved together, or not at all
        DB::transaction(function () use ($isLogged, $request, $project, $before) {
            $project->saveOrFail();

            if ($isLogged) {
                $this->logEdit($request, $project, $before);
            }
        });
        if (!$project->id or !$project->hasSubmittedClosure()) {
            // Don't update participants if closure is submitted
            // Edit page only allows editing of organizers, not other types of participant.
            $roleField = 'organizers';
            $role = 'organizer';
            if ($request->filled($roleField)) {
                $inputParticipants = new Collection($request->input($roleField, []));
                $newParticipants = new Collection();
                $users = User::whereIn('student_id', [...$inputParticipants->pluck('student_id'), ...$existingParticipants->pluck('student_id')])
                    ->get();
                foreach ($inputParticipants as $student) {
                    // Add / edit existing
                    if (!empty($student['student_id'])) {
                        $user = $users->firstWhere('student_id', $student['student_id']); /* ?? User::firstOrCreate(['email' => $student['email']], [
                        'name' => ($student['title'] ?? '') . $student['first_name'] . ' ' . $student['last_name'],
                        'student_id' => $student['student_id'],
                    ]); */
                        if ($participant = $existingParticipants->where('user_id', $user->id)->first()) {
                            // Existing
                            if ($participant->type != $role) {
                                $participant->type = $role;
                                $participant->save();
                            }
                        } else {
                            $newParticipants->push(['user_id' => $user->id, 'type' => $role]);
                        }
                    }
                }
                if ($newParticipants->isNotEmpty()) {
                    $project->participants()->createMany($newParticipants);
                }
                // Delete unused existings
                $deleteIds = $users->whereIn('student_id', $inputParticipants->pluck('student_id'))->pluck('id');
                $project->participants()->whereNotIn('user_id', $deleteIds)->where('type', $role)->delete();
            }
        }

        return redirect()->route('projects.index')->with('flash.banner', 'บันทึกโครงการ เลขที่ ' . $project->year . '-' . $project->number . ' แล้ว')->with('flash.bannerStyle', 'success');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id) {
        //
    }

    /**
     * @throws CopyFileException
     * @throws CreateTemporaryFileException
     */
    private const LOGGED_FIELDS = [
        'name' => 'ชื่อโครงการ', 'advisor' => 'อาจารย์ที่ปรึกษา', 'department_id' => 'หน่วยงาน (รหัส)',
        'type' => 'ประเภท', 'recurrence' => 'ความถี่', 'period_start' => 'วันเริ่ม', 'period_end' => 'วันสิ้นสุด',
        'duration' => 'ระยะเวลา', 'estimated_attendees' => 'จำนวนผู้เข้าร่วม', 'background' => 'หลักการและเหตุผล',
        'aims' => 'วัตถุประสงค์', 'outcomes' => 'ผลที่คาดว่าจะได้รับ', 'sdgs' => 'SDGs',
        'objectives' => 'ตัวชี้วัด', 'expense' => 'รายจ่าย',
    ];

    private const LOGGED_COLUMNS = [
        'name' => 'รายการ', 'type' => 'ประเภท', 'source' => 'แหล่งงบ', 'amount' => 'งบที่ขอ', 'paid' => 'จ่ายจริง',
        'goal' => 'เป้าหมาย', 'method' => 'วิธีประเมิน', 'result' => 'ผล', 'percentage' => 'ร้อยละ',
    ];

    private function editableValues(Project $project): array {
        $values = $project->only(array_keys(self::LOGGED_FIELDS));
        foreach (['period_start', 'period_end'] as $field) {
            $values[$field] = $values[$field]?->format('Y-m-d');
        }

        return $values;
    }

    private function logEdit(Request $request, Project $project, array $before): void {
        $after = $this->editableValues($project);
        $changes = [];
        $compare = function (string $label, mixed $old, mixed $new) use (&$changes) {
            $text = fn(mixed $value) => is_array($value) ? implode(', ', $value) : (string) $value;
            if ($text($old) !== $text($new)) {
                $short = fn(mixed $value) => Str::limit($text($value), 60) ?: '-';
                $changes[] = $label.': '.$short($old).' → '.$short($new);
            }
        };

        foreach (self::LOGGED_FIELDS as $field => $label) {
            if (!in_array($field, ['objectives', 'expense'])) {
                $compare($label, $before[$field], $after[$field]);
                continue;
            }
            $old = array_values($before[$field] ?? []);
            $new = array_values($after[$field] ?? []);
            for ($i = 0; $i < max(count($old), count($new)); $i++) {
                foreach (self::LOGGED_COLUMNS as $column => $columnLabel) {
                    $compare("$label ".($i + 1)." $columnLabel", $old[$i][$column] ?? null, $new[$i][$column] ?? null);
                }
            }
        }

        if (empty($changes)) {
            return;
        }
        activity()->causedBy($request->user())->performedOn($project)->event('faculty_edit')
            ->withProperties(['old' => $before, 'new' => $after])
            ->log('อาจารย์แก้ไขข้อมูลโครงการ — '.implode('; ', $changes));
    }

    public function generateApprovalDocument(Request $request, Project $project) {
        $project->load('department', 'participants', 'participants.user');
        $ranger = (new Ranger('th'))->setDateType(IntlDateFormatter::LONG);
        $template = new TemplateProcessor(storage_path('project_approval_template.docx'));
        $template->setValues([
            'doc_number' => '...../' . Helper::buddhistYear(),
            'date' => Carbon::now()->locale('th')->isoFormat('D MMMM ') . Helper::buddhistYear(),
            'name' => $project->name,
            'number' => $project->getNumber(),
            'department' => in_array($project->department->sequence, [2, 3, 4]) ? $project->department->name : 'สโมสรนิสิตคณะแพทยศาสตร์ จุฬาลงกรณ์มหาวิทยาลัย',
            'period' => (($project->period_start == $project->period_end) ? 'ในวันที่ ' : 'ระหว่างวันที่ ') . $ranger->format($project->period_start, $project->period_end),
            'aims' => call_user_func(function ($text) {
                $aims = explode("\n", $text);
                $aims[count($aims) - 1] = 'และ' . $aims[count($aims) - 1];

                return implode(' ', $aims);
            }, $project->aims),
            'is_budget_required_txt' => (array_filter($project->expense, function ($e) {
                return in_array($e['source'], ['ฝ่ายกิจการนิสิต', 'งานกิจการนิสิต', 'กองทุนอื่นของคณะ']);
            })) ? 'พร้อมงบประมาณสนับสนุน' : '',
            'contact_name' => $request->user()->name,
            'contact_phone' => '.............',
            'signer_advisor_name' => $project->advisor,
            'signer_s2_title' => 'ประธานฝ่าย/ประธานนิสิตแพทย์ชั้นปีที่.....',
            'signer_s3_title' => 'อุปนายกงาน .....',
            'signer_s4_title' => "นายกสโมสรนิสิต\nคณะแพทยศาสตร์ จุฬาลงกรณ์มหาวิทยาลัย",
            'background' => $project->background,
            'sdgs' => $project->sdgs
                ? ('สอดคล้องกับเป้าหมายข้อที่ '.implode(', ', $project->sdgs)) : 'ไม่มีเป้าหมายที่สอดคล้อง',
        ]);
        if ($organizer = $project->participants->where('type', 'organizer')->first()) {
            $template->setValues([
                'signer_s1_name' => '(' . $organizer->user->name . ')',
                'signer_s1_title' => 'นิสิตผู้รับผิดชอบโครงการ'
            ]);
        }
        $template->cloneRowAndSetValues('organizers_number', $project->participants->where('type', 'organizer')->map(fn(ProjectParticipant $participant, int $i) => [
            'organizers_number' => $i + 1,
            'organizers_name' => $participant->user->name,
            'organizers_id' => $participant->user->student_id
        ])->all());
        $template->cloneRowAndSetValues('expense_name', array_map(function (array $ex) {
            return ['expense_name' => $ex['name'] ?? '', 'expense_type' => $ex['type'] ?? '', 'expense_source' => $ex['source'] ?? '', 'expense_amount' => number_format($ex['amount'] ?? 0, 2)];
        }, $project->expense));
        $template->cloneRowAndSetValues('objectives_goal', array_map(function (array $o) {
            return ['objectives_goal' => $o['goal'], 'objectives_method' => $o['method']];
        }, $project->objectives));
        $template->cloneRowAndSetValues('aims_number', call_user_func(function ($text) {
            $aims = explode("\n", $text);
            $return = [];
            foreach ($aims as $i => $aim) {
                $return[] = ['aims_number' => $i + 1, 'aims_text' => $aim];
            }

            return $return;
        }, $project->aims));
        $template->cloneRowAndSetValues('outcomes_number', call_user_func(function ($text) {
            $outcomes = explode("\n", $text);
            $return = [];
            foreach ($outcomes as $i => $outcome) {
                $return[] = ['outcomes_number' => $i + 1, 'outcomes_text' => $outcome];
            }

            return $return;
        }, $project->outcomes));

        $tmpPath = tempnam(storage_path(), 'tmp-projectapproval-');
        $template->saveAs($tmpPath);

        return response()->download($tmpPath, $project->getNumber().' Project Approval.docx')->deleteFileAfterSend();
    }

    /**
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function generateSummaryDocument(Request $request, Project $project) {
        $project->load('department', 'participants', 'participants.user');
        $ranger = (new Ranger('th'))->setDateType(IntlDateFormatter::LONG);
        $template = new TemplateProcessor(storage_path('project_summary_template.docx'));
        $template->setValues([
            'doc_number' => '...../' . Helper::buddhistYear(),
            'date' => Carbon::now()->locale('th')->isoFormat('D MMMM ') . Helper::buddhistYear(),
            'name' => $project->name,
            'number' => $project->getNumber(),
            'department' => in_array($project->department->sequence, [2, 3, 4]) ? $project->department->name : 'สโมสรนิสิตคณะแพทยศาสตร์ จุฬาลงกรณ์มหาวิทยาลัย',
            'period' => (($project->period_start == $project->period_end) ? 'ในวันที่ ' : 'ระหว่างวันที่ ') . $ranger->format($project->period_start, $project->period_end),
            'duration' => $project->duration,
            'is_budget_required_txt' => (array_filter($project->expense, function ($e) {
                return in_array($e['source'], ['ฝ่ายกิจการนิสิต', 'งานกิจการนิสิต', 'กองทุนอื่นของคณะ']);
            })) ? 'พร้อมงบประมาณสนับสนุน' : '',
            'contact_name' => $request->user()->name,
            'contact_phone' => '.............',
            'signer_advisor_name' => $project->advisor,
        ]);
        if ($organizer = $project->participants->where('type', 'organizer')->first()) {
            $template->setValues([
                'signer_s1_name' => $organizer->user->name,
            ]);
        }
        $template->cloneRowAndSetValues('organizers_number', $project->participants->where('type', 'organizer')->map(fn(ProjectParticipant $participant, int $i) => [
            'organizers_number' => $i + 1,
            'organizers_name' => $participant->user->name,
            'organizers_id' => $participant->user->student_id
        ])->all());
        $template->cloneRowAndSetValues('exp_name', $project->expense ? array_map(function (array $ex) {
            return [
                'exp_name' => $ex['name'] ?? '',
                'exp_type' => $ex['type'] ?? '',
                'exp_source' => $ex['source'] ?? '',
                'exp_amount' => number_format($ex['amount'] ?? 0, 2),
                'exp_paid' => number_format($ex['paid'] ?? 0, 2),
            ];
        }, $project->expense) : [
            [
                'exp_name' => 'ไม่ได้ใช้งบประมาณ',
                'exp_type' => '',
                'exp_source' => '',
                'exp_amount' => '',
                'exp_paid' => '',
            ],
        ]);
        // Set total expense
        $template->setValues([
            'exp_t_amnt' => number_format(array_reduce($project->expense, function ($carry, $item) {
                return $carry + ($item['amount'] ?? 0);
            }, 0), 2),
            'exp_t_paid' => number_format(array_reduce($project->expense, function ($carry, $item) {
                return $carry + ($item['paid'] ?? 0);
            }, 0), 2),
        ]);
        $aims = explode("\n", $project->aims);
        $objectiveCount = max(count($aims), count($project->objectives));
        $objectiveSum = [];
        for ($i = 0; $i < $objectiveCount; $i++) {
            $objectiveSum []= [
                'objectives_goal' => $project->objectives[$i]['goal'] ?? '...',
                'objectives_result' => isset($project->objectives[$i]['result']) ? ($project->objectives[$i]['result'].' ('.($project->objectives[$i]['percentage'] ?? '').'%)') : '...',
                'aims_text' => $aims[$i] ?? '...',
            ];
        }
        $template->cloneRowAndSetValues('objectives_goal', $objectiveSum);

        // Calculate average percentage
        $totalPercentage = $countPercentage = 0;
        foreach ($project->objectives as $objective) {
            if (isset($objective['percentage'])) {
                $totalPercentage += $objective['percentage'];
                $countPercentage++;
            }
        }
        $template->setValues([
            'total_percent' => $countPercentage ? number_format($totalPercentage / $countPercentage, 2) : '...',
        ]);

        // Set participant list
        if ($project->participants->count() <= 700) {
            $template->cloneRowAndSetValues('ptcp_no', $project->participants->map(fn(ProjectParticipant $participant, int $i) => [
                'ptcp_no' => $i + 1,
                'ptcp_name' => $participant->user->name,
                'ptcp_id' => $participant->user->student_id,
                'ptcp_type' => ProjectParticipant::TYPES_OPTIONS[$participant->type] ?? $participant->type,
                'ptcp_title' => $participant->title ?? '-',
            ])->toArray());
        } else {
            // Too many participants
            $template->cloneRowAndSetValues('ptcp_no', [
                [
                    'ptcp_no' => '',
                    'ptcp_name' => 'แนบรายชื่อผู้รับผิดชอบแทนหน้านี้',
                    'ptcp_id' => 'จากเมนู "พิมพ์" ที่ส่วน "นิสิตผู้เกี่ยวข้อง" ในหน้าข้อมูลโครงการ',
                    'ptcp_type' => '',
                    'ptcp_title' => '',
                ],
            ]);
        }

        $tmpPath = tempnam(storage_path(), 'tmp-projectsummary-');
        $template->saveAs($tmpPath);

        return response()->download($tmpPath, $project->getNumber() . ' Project Summary.docx')->deleteFileAfterSend();
    }

    public function searchNewParticipant(Request $request) {
        $this->validate($request, [
            'q' => 'required|string|min:7',
        ]);
        $q = $request->input('q');
        $studentQuery = User::query();
        if (is_numeric($q) and strlen($q) == 10) {
            $studentQuery = $studentQuery->where('student_id', $q);
        } elseif (is_numeric($q) and strlen($q) >= 7 and strlen($q) <= 10) {
            $studentQuery = $studentQuery->where('student_id', 'LIKE', $q.'%');
        } else {
            if (!str_contains($q, '@')) {
                $q = $q.'@docchula.com';
            }
            $studentQuery = $studentQuery->where('email', $q.'@docchula.com');
        }
        if (!$student = $studentQuery->first()) {
            $vestaResponse = VestaClient::retrieveStudent($q, $request->user()->email, ['student_id', 'title', 'first_name', 'last_name', 'nickname', 'email']);
            if ($vestaResponse->successful()) {
                $data = $vestaResponse->json();
                $student = User::updateOrCreate([
                    'email' => $data['email'],
                ], [
                    'name' => ($data['title'] ?? '').$data['first_name'].' '.$data['last_name'],
                    'student_id' => $data['student_id'],
                ]);
                $student->nickname = $data['nickname'];
            } else {
                return response()->json(['error' => 'ไม่พบนิสิตที่ค้นหา'], 404);
            }
        }

        return response()->json($student->only(['name', 'student_id', 'nickname']));
    }

    public function addParticipant(Request $request, Project $project) {
        $this->validate($request, [
            'student_ids' => 'required|array',
            'student_ids.*' => 'numeric|digits:10',
            'type' => 'required|string|in:organizer,staff,attendee'
        ]);
        $this->authorize('update-project', $project);
        if ($project->hasSubmittedClosure() and Gate::denies('faculty-action')) {
            return back()->with('flash.banner', 'ไม่อนุญาตให้เพิ่มนิสิตผู้เกี่ยวข้องหลังส่งรายงานผลโครงการ')->with('flash.bannerStyle', 'danger');
        }
        $toAdd = [];
        foreach ($request->input('student_ids') as $studentId) {
            if (!$user = User::where('student_id', $studentId)->first()) {
                return back()->with('flash.banner', 'ไม่สามารถเพิ่มนิสิตผู้เกี่ยวข้องได้ : ไม่พบเลขประจำตัวนิสิต ' . $studentId)->with('flash.bannerStyle', 'danger');
            } elseif ($project->participants->where('user_id', $user->id)->isEmpty()) {
                $toAdd [] = [
                    'user_id' => $user->id,
                    'type' => $request->input('type')
                ];
            }
        }
        if (count($toAdd) > 0) {
            $project->participants()->createMany($toAdd);

            return back()->with('flash.banner', 'เพิ่มนิสิตผู้เกี่ยวข้อง ' . count($toAdd) . ' คนแล้ว')->with('flash.bannerStyle', 'success');
        } else {
            return back()->with('flash.banner', 'ไม่มีการเพิ่มนิสิตผู้เกี่ยวข้อง')->with('flash.bannerStyle', 'danger');
        }
    }

    public function removeParticipant(ProjectParticipant $participant) {
        $participant->load(['project', 'user']);
        $this->authorize('update-project', $participant->project);
        if ($participant->project->hasSubmittedClosure()) {
            return back()->with('flash.banner', 'ไม่อนุญาตให้เพิ่มนิสิตผู้เกี่ยวข้องหลังส่งรายงานผลโครงการ')->with('flash.bannerStyle', 'danger');
        }
        $participant->delete();

        return back()->with('flash.banner', 'ลบ ' . $participant->user->name . ' แล้ว')->with('flash.bannerStyle', 'success');
    }

    public function editParticipant(Request $request, ProjectParticipant $participant) {
        $this->validate($request, [
            'type' => 'required|string|in:organizer,staff,attendee',
            'title' => 'nullable|string|max:255',
        ]);
        $participant->load(['project', 'user']);
        $this->authorize('update-project', $participant->project);
        if ($participant->project->hasSubmittedClosure() and $request->user()->cannot('faculty-action')) {
            return back()->with('flash.banner', 'ไม่อนุญาตให้แก้ไขหลังส่งรายงานผลโครงการ')->with('flash.bannerStyle', 'danger');
        }
        $participant->type = $request->input('type');
        $participant->title = $request->input('title');
        $participant->save();

        return back()->with('flash.banner', 'แก้ไข '.$participant->user->name.' แล้ว')->with('flash.bannerStyle', 'success');
    }

    public function importParticipantUpload(Request $request) {
        if ($request->filled('project')) {
            $project = Project::findOrFail($request->input('project'));
            $this->authorize('update-project', $project);
            if ($project->hasSubmittedClosure()) {
                return back()->with('flash.banner', 'ไม่อนุญาตให้เพิ่มนิสิตผู้เกี่ยวข้องหลังส่งรายงานผลโครงการ')->with('flash.bannerStyle', 'danger');
            }
        } elseif ($request->filled('activity')) {
            $this->authorize('faculty-action');
            $project = Activity::findOrFail($request->input('activity'));
        } else {
            abort(400, 'Missing argument');
        }
        $this->validate($request, [
            'import' => 'required|file|mimes:csv,xlsx,xls',
        ]);
        $uploadedFile = $request->file('import');
        $import = SimpleExcelReader::create($uploadedFile->path(), $uploadedFile->clientExtension())->getRows();
        $toAdd = collect();
        $messages = [];
        foreach ($import as $row) {
            if (empty($row['student_id']) or strlen($row['student_id']) < 10) {
                $messages [] = 'ERROR: student_id ไม่ถูกต้อง';
                break;
            }
            if (empty($row['type'])) {
                $row['type'] = null; // set to null if undefined or empty (must also detect empty value to handle existing blank cell)
            }
            if ($request->filled('project') and (empty($row['type']) or !in_array($row['type'], ['organizer', 'staff', 'attendee']))) {
                $messages [] = 'ERROR: type ไม่ถูกต้อง';
                break;
            } elseif ($request->filled('activity') and !in_array($row['type'], ['organizer', 'staff', 'attendee', ''])) {
                $messages [] = 'ERROR: ข้อมูลบทบาท (type) ไม่ถูกต้อง';
                break;
            }
            if (!empty($row['title'])) {
                $titleLength = mb_strlen($row['title']);
                if ($titleLength > 90) {
                    $messages [] = 'ERROR: ตำแหน่ง (title) ยาวเกินไป: '.$row['title'];
                    break;
                }
                $row['title'] = Helper::stripEmoji($row['title']);
                if (mb_strlen($row['title']) != $titleLength) {
                    $messages [] = 'WARNING: ตัดอักขระต้องห้ามออกจากชื่อตำแหน่ง (title): '.$row['title'];
                }
            }
            if (!$student = User::where('email', $row['student_id'])->orWhere('student_id', $row['student_id'])->first()) {
                $vestaResponse = VestaClient::retrieveStudent($row['student_id'], $request->user()->email, ['student_id', 'title', 'first_name', 'last_name', 'nickname', 'email']);
                if ($vestaResponse->successful()) {
                    $data = $vestaResponse->json();
                    $student = User::updateOrCreate([
                        'email' => $data['email'],
                    ], [
                        'name' => ($data['title'] ?? '').$data['first_name'].' '.$data['last_name'],
                        'student_id' => $data['student_id'],
                    ]);
                } else {
                    $messages [] = 'WARNING: ' . $row['student_id'] . ' ไม่พบนิสิต';
                    continue;
                }
            }
            if ($existingParticipant = $project->participants->where('user_id', $student->id)->first()) {
                if ($existingParticipant->type != $row['type'] or $existingParticipant->title != ($row['title'] ?? '')) {
                    $toAdd->add([
                        'user_id' => $student->id,
                        'user_name' => $student->name,
                        'type' => $row['type'],
                        'title' => $row['title'] ?? NULL,
                        'existing' => true,
                    ]);
                    $messages [] = 'WARNING: ' . $row['student_id'] . ' มีอยู่แล้วแต่ข้อมูลไม่ตรงกัน ระบบจะบันทึกข้อมูลใหม่';
                } else {
                    $messages [] = 'WARNING: ' . $row['student_id'] . ' มีอยู่แล้ว';
                }
            } else {
                $toAdd->add([
                    'user_id' => $student->id,
                    'user_name' => $student->name,
                    'type' => $row['type'],
                    'title' => $row['title'] ?? NULL,
                    'existing' => false,
                ]);
            }
        }
        if (count($toAdd) > 0) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'preview' => $toAdd->map(function ($item) {
                        unset($item['user_id']);

                        return $item;
                    }),
                    'import' => Crypt::encrypt($toAdd->toArray()),
                    'messages' => $messages,
                ],
            ]);
        } else {
            $messages [] = 'ERROR: ไม่มีข้อมูลที่สามารถบันทึกได้';

            return response()->json([
                'status' => 'fail',
                'data' => [
                    'preview' => NULL,
                    'import' => NULL,
                    'messages' => $messages,
                ],
            ]);
        }
    }

    public function importParticipantCommit(Request $request, Project $project) {
        if ($request->filled('project')) {
            $project = Project::findOrFail($request->input('project'));
            $this->authorize('update-project', $project);
            if ($project->hasSubmittedClosure()) {
                return back()->with('flash.banner', 'ไม่อนุญาตให้เพิ่มนิสิตผู้เกี่ยวข้องหลังส่งรายงานผลโครงการ')->with('flash.bannerStyle', 'danger');
            }
        } elseif ($request->filled('activity')) {
            $this->authorize('faculty-action');
            $project = Activity::findOrFail($request->input('activity'));
        } else {
            abort(400, 'Missing argument');
        }
        try {
            $toAdd = Crypt::decrypt($request->input('import'));
        } catch (DecryptException) {
            return back()->with('flash.banner', 'Unable to parse participant data.')->with('flash.bannerStyle', 'danger');
        }
        foreach ($toAdd as $item) {
            $project->participants()->updateOrCreate(['user_id' => $item['user_id']], [
                'type' => $item['type'],
                'title' => $item['title'] ?? NULL,
            ]);
        }

        return back()->with('flash.banner', 'เพิ่ม/แก้ไขนิสิตผู้เกี่ยวข้อง ' . count($toAdd) . ' คนแล้ว')->with('flash.bannerStyle', 'success');
    }

    /**
     * @throws AuthorizationException
     * @throws Exception
     */
    public function exportParticipant(Project $project) {
        $this->authorize('update-project', $project);
        $participants = $project->participants()->with('user')->get()->map(function (ProjectParticipant $participant, int $i) {
            return [
                $i + 1,
                $participant->user->name,
                ProjectParticipant::TYPES_OPTIONS[$participant->type] ?? $participant->type,
                $participant->title,
            ];
        });

        $spreadsheet = IOFactory::load(storage_path('export_participant_template.xlsx'));
        $worksheet = $spreadsheet->getActiveSheet();
        $worksheet->setCellValue('A1', 'รายชื่อนิสิตผู้เกี่ยวข้อง โครงการ' . $project->name);
        $worksheet->setCellValue('A2', $project->period_start->format('j F Y') . ' - ' . $project->period_end->format('j F Y'));
        $worksheet->fromArray($participants->toArray(), NULL, 'A4');
        $tmpPath = tempnam(storage_path(), 'tmp-participant-');
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmpPath);

        return response()->download($tmpPath, $project->getNumber().' Project Participants.xlsx')->deleteFileAfterSend();
    }

    public function advisorList()
    {
        return response()->json(Project::advisorList());
    }
}
