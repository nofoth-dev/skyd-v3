# تقرير فحص شامل — SkyD v3

> تاريخ الفحص: 2026-05-25 · 130/130 اختبار ينجح من البداية
> النطاق: 13 model · 14 controller · 3 service · 13 view · 30 migration · 12,665 سطر إجمالي

---

## ✅ ما يعمل بصورة صحيحة

### النظام الجوهري (rock-solid)

- **حساب الـ KPI** ([FactorCalculator::kpiPoint](app/Services/FactorCalculator.php#L96-L131)) — يطابق صيغة شيت Eman بالضبط، edge cases معالجة (area=-1 sentinel، area=null، method=leave).
- **التقويم العماني** ([WorkingHoursCalendar](app/Services/WorkingHoursCalendar.php)) — الجمعة/السبت عطلة، 09:00–17:00 ساعات العمل، `addWorkingHours` و `workingDaysBetween` صحيحان حتى في حالة الـ remainderHours صفر (يضع `endHour` بدلاً من تجاوز يوم).
- **جدولة الأعمدة P/Q/S/T** ([TaskScheduler](app/Services/TaskScheduler.php)) — منطقياً سليمة، تستخدم evaluation_start كنقطة بداية، تربط `previousAssigneeTask` بثلاث طبقات fallback (queue_order > assigned_date > id).
- **DAG cascade** ([WorkflowTask::complete](app/Models/WorkflowTask.php#L379-L424)) — تكرر على كل المهام المقفلة في الـ workflow لضمان أن sequential-fallback يعمل لا DAG-explicit فقط. لف العملية بـ `DB::transaction` صحيح.
- **Auto-sync template ↔ workflow** ([WorkflowTemplateTask::booted](app/Models/WorkflowTemplateTask.php#L20-L45)) — model hook على `saved` ينقل تعديلات الـ template تلقائياً لكل workflow مرتبط (add، reorder، prerequisites).
- **Cycle detection في DAG** ([WorkflowTaskController::wouldCreateCycle](app/Http/Controllers/WorkflowTaskController.php#L229-L253)) — BFS forward من كل prereq يمنع loops قبل الـ persist.
- **Self-review guard** ([TaskCaseRequestController::assertNotSelfReview](app/Http/Controllers/TaskCaseRequestController.php#L176-L182)) — PM الذي يحمل دور engineer لا يستطيع الموافقة على طلب نفسه.
- **Subtask rebalancing** ([Subtask::rebalanceFor](app/Models/Subtask.php#L178-L198)) — أي تغيير على عدد subtasks أو parent.expected_hours يعيد توزيع الساعات بالتساوي تلقائياً.
- **Notification scoping** ([NotificationController](app/Http/Controllers/NotificationController.php)) — كل query مقيد بـ `Auth::user()->notifications()`، لا يمكن لمستخدم الوصول لإشعارات غيره.
- **Drag-and-drop** على الـ /sheet — native HTML5 بدون مكتبة، event delegation على tbody، يستثني subtasks و ad-hoc من الـ reorder بشكل صحيح.
- **Toast system** عالمي في layout.blade.php (3 أنواع، auto-dismiss، escape HTML).
- **Frozen rule على دور المحاسب** — accountant يقدر يستحدث `employee_status='done'` على المهام المالية فقط، الـ `complete()` (الذي يكاسكيد) محصور بـ admin/PM.
- **Eligibility enforcement** على TSR ↔ assignee في WorkflowTaskController + SubtaskController + AdHocTaskController.
- **Test coverage**: 130 tests / 400 assertions تغطي FactorCalculator (38)، Scheduler، Cascade، TemplateApply، Reorder، Seeder.

---

## 🔴 أعطال حرجة (Critical)

### 1. غياب auth gates على read endpoints (data exposure)
**الملفات:** [ProjectController](app/Http/Controllers/ProjectController.php#L23-L28), [ClientController](app/Http/Controllers/ClientController.php#L22-L27), [TsrController](app/Http/Controllers/TsrController.php#L24-L27), [WorkflowController](app/Http/Controllers/WorkflowController.php#L36-L43), [WorkflowTemplateController](app/Http/Controllers/WorkflowTemplateController.php#L27-L32).

```php
// ProjectController::index
public function index(): JsonResponse
{
    return response()->json(Project::with(...)->get());  // ← لا توجد بوابة
}
```

أي مستخدم مصادق (engineer، freelancer، accountant) يستطيع استدعاء `GET /projects`، `GET /clients`، `GET /tsrs` مباشرة عبر API ويرى كل البيانات. الـ Blade views تخفي بعض الشاشات حسب الدور، لكن JSON endpoints مفتوحة بالكامل.

**الإصلاح:** أضف `$this->authorizeManager()` أو bouquet مناسب لكل `index()` و `show()`. أو نموذج أوسع: middleware عام على كل الـ apiResource.

### 2. الـ queue القديم لا يُعاد حسابه عند تغيير المسؤول
**الموقع:** [WorkflowTask::saved hook line 173-175](app/Models/WorkflowTask.php#L173-L175).

```php
if ($task->assigned_to) {
    $scheduler->recomputeAssigneeQueue($task->assigned_to);
}
```

حين يتغير `assigned_to` من A إلى B، الكود يعيد حساب queue الجديد B فقط. queue الموظف A يبقى يحتوي على المهمة ضمن سلسلته (في الذاكرة المُحسوبة سابقاً). الـ scheduler يعتمد على `previousAssigneeTask` فيقرأ من DB مباشرة فالحسابات الجديدة صحيحة، لكن **القيم المخزنة على الـ workflow_tasks** الأخرى لـ A (P/Q/S) لا تُعاد بناءها رغم أن سلسلة A تغيرت.

**الإصلاح:**
```php
$oldAssignee = $task->getOriginal('assigned_to');
if ($oldAssignee && $oldAssignee !== $task->assigned_to) {
    $scheduler->recomputeAssigneeQueue($oldAssignee);
}
if ($task->assigned_to) {
    $scheduler->recomputeAssigneeQueue($task->assigned_to);
}
```

### 3. `Workflow::syncFromTemplate` يضع المهام الجديدة `status='open'` ويتجاوز فحص الـ prereqs
**الموقع:** [Workflow.php line 192](app/Models/Workflow.php#L192).

```php
$created = WorkflowTask::create([
    'workflow_id' => $this->id,
    'tsr_id'      => $tt->tsr_id,
    ...
    'status'      => 'open',  // ← يجب أن يكون 'locked' ثم openIfReady
]);
```

إن أضاف admin مهمة جديدة لـ Diamond template، وهذه المهمة في DAG يجب أن تنتظر "Architecture Finalizing"، الـ sync يفتحها فوراً على Nile Townhouse رغم أن Architecture Finalizing لم يكتمل بعد.

**الإصلاح:** أنشئها بـ `status='locked'` ثم استدعِ `$created->openIfReady()` بعد إنشاء DAG edges.

### 4. لا rate limiting على `POST /login`
**الموقع:** [routes/web.php line 21](routes/web.php#L21).

```php
Route::post('/login', [AuthController::class, 'login']);
```

Brute force ممكن نظرياً — قائمة المستخدمين صغيرة (~10) فالخطر محدود لكن غير معدوم. Laravel الافتراضي يوفر `throttle` middleware.

**الإصلاح:**
```php
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
```

---

## 🟠 أخطاء منطقية وفجوات هامة (High)

### 5. وثائق متضاربة مع الكود
- [config/factors.php lines 70-75](config/factors.php#L70-L75): يقول "Task-level case (edit/redesign) is intentionally NOT in this formula" — **متناقض** مع الكود الذي يطبّق case في [FactorCalculator::kpiPoint line 130](app/Services/FactorCalculator.php#L130) (بعد التعديل الأخير الذي طلبتيه).
- [sheet.blade.php line 363](resources/views/sheet.blade.php#L363) tooltip يقول `Edit 0.35 · Re-design 0.80` — **الأرقام خاطئة**. القيم الفعلية في `factors.case`: `edit=0.27, redesign=0.79`.

**الإصلاح:** حدّث التعليقات + tooltip لتعكس الواقع.

### 6. `Workflow::refreshCompletion` يحوّل workflows فارغة إلى `'completed'`
**الموقع:** [Workflow.php line 120-132](app/Models/Workflow.php#L120-L132).

```php
$hasOpen = $this->tasks()->whereIn('status', ['locked', 'open', 'in_progress'])->exists();
if (! $hasOpen && $this->status !== 'completed') {
    $this->update(['status' => 'completed', ...]);
}
```

إن حُذفت كل المهام من workflow (افتراضياً غير ممكن من UI لكن ممكن عبر API)، `hasOpen = false` → status flips to `'completed'` → ثم hook على Workflow يحوّل project.status إلى `'done'`. مشروع بدون مهام يصبح "Done" زوراً.

**الإصلاح:** أضف شرط `&& $this->tasks()->exists()` قبل التحويل.

### 7. `WorkflowTask::isReady` يعالج `'skipped'` كأنه not-done
**الموقع:** [WorkflowTask.php line 254](app/Models/WorkflowTask.php#L254).

```php
return ! $previous || $previous->status === 'done';
```

في الـ sequential fallback، فقط `'done'` تفتح التالي. لكن status enum يشمل `'skipped'` (وفقاً لـ `statusTone` في sheet view). مهمة skipped تبقي اللاحقة محبوسة.

**الإصلاح:** `in_array($previous->status, ['done', 'skipped'], true)`.

### 8. `TaskCaseRequest::approve` لا يفتح المهمة المغلقة
**الموقع:** [TaskCaseRequest.php line 50-67](app/Models/TaskCaseRequest.php#L50-L67).

```php
$task->case = $this->to_case;
$task->employee_status = 'to_do';  // ← يفتح الجانب الموظف فقط
$task->save();
```

إن المهمة كانت `status='done'` (الإدارة أغلقتها)، الموافقة على case-request تعيد `employee_status='to_do'` لكن `status` يبقى `'done'` — المهندس لا يقدر يبدأ العمل (في UI controller line 121: `if ($task->status === 'locked')` و line 128: `if ($task->employee_status === 'done')` يرفضان). فعلياً المهندس مغلق حتى لو وُفّقت الطلب.

**الإصلاح:** أعد status إلى `'in_progress'` أو `'open'` عند الموافقة.

### 9. `Project::status='done' && financialStatus !== 'paid'` بدون تحذير
المشروع يقدر يكون مُسلَّم لكن غير مدفوع، النظام يقبل بلا تنبيه. مذكور في [accounting_enhance.md](accounting_enhance.md) #13.

### 10. تعيين `assigned_to` بدون فحص صلاحية الدور
**الموقع:** [WorkflowTaskController line 144](app/Http/Controllers/WorkflowTaskController.php#L144).

```php
'assigned_to' => ['nullable', 'exists:users,id'],
```

أي user_id موجود يُقبل. admin يستطيع تعيين مهمة لـ business developer أو accountant (مع أنه يفترض المهام لـ engineer/freelancer). الـ TSR eligibility يفحص فقط لو الـ TSR محدد له eligible users.

**الإصلاح:** أضف شرط يضمن الـ assignee له دور engineer أو freelancer (أو secondary role منهما).

### 11. `WorkflowTask::created` hook ينشئ subtasks بـ `'locked'` بغض النظر عن حالة الـ parent
**الموقع:** [WorkflowTask.php line 110-117](app/Models/WorkflowTask.php#L110-L117).

```php
foreach ($subtaskTsrs as $i => $stsr) {
    Subtask::create([
        ...,
        'status' => 'locked',
    ]);
}
```

إن أُنشئت مهمة parent بعد بداية workflow وحالتها فوراً `'open'`، الـ subtasks تبقى `'locked'`. ثم في line 124-127 يستدعى `openIfReady` على الـ parent، الذي بدوره يفتح subtasks. هذا يعمل، لكن سيناريو الـ INSERT متعدد الخطوات (insert ثم set status ثم save) يخلق window من mismatch.

### 12. `TaskScheduler::recomputeAssigneeQueue` تعقيد O(N²) في تتابع saves
كل save على WorkflowTask يستدعي `recomputeAssigneeQueue(user_id)`، الذي بدوره يقرأ N مهام للموظف ويعيد حساب كل واحدة (كل recompute = 1 save = 1 hook trigger). إذا الـ hook نفسه يطلق recompute أخرى — لكن `saveQuietly` في `recompute()` يمنع الحلقة. OK.
**التحفظ:** الأمر يبقى O(N) في الـ worst case لكل save خارج الـ scheduler. لو batch تعديل 20 مهمة، 20×N حساب. مع N=30 = 600 query. مقبول حالياً.

---

## 🟡 مشاكل أداء / N+1 (Medium)

### 13. **`WorkflowTask::created` يجلب TSRs** على كل create
```php
$subtaskTsrs = Tsr::where('parent_tsr_id', $task->tsr_id)->where('kind', 'subtask')->get();
```
لتطبيق VIP template (28 مهمة) → 28 queries. الـ catalog الحالي لا يحتوي على أي TSR من نوع subtask، فالاستعلام يرجع فارغاً دائماً. لكن لو أضيف subtask TSR لاحقاً، الكلفة قائمة.

### 14. **`TsrController::reparentLiveSubtasks`** يستخدم `each` + query داخلي
[TsrController line 162-197](app/Http/Controllers/TsrController.php#L162-L197): لكل subtask يبحث عن `WorkflowTask::where(...)->first()`. N+1.

### 15. **`WorkflowTaskController::wouldCreateCycle`** BFS مع `Model::find` في الحلقة
[WorkflowTaskController line 244](app/Http/Controllers/WorkflowTaskController.php#L244):
```php
$next = WorkflowTask::find($current)?->dependents()->pluck(...)->all() ?? [];
```
لكل عقدة في الـ BFS = 2 queries. لـ DAG بحجم 30 مهمة = ~60 queries.

### 16. **`WorkflowTemplateTask::saved` cascade** يستدعي `syncFromTemplate` على كل workflow
لو الـ template مستخدم من 50 مشروع، أي تعديل على template task يطلق 50 sync كاملة. حالياً لا يبدو خطر (3 templates × ≤3 projects each)، لكن إذا توسّع.

### 17. **`CRM view` eager-loads كل التسلسل** `with(['projects.workflow.tasks'])`
[crm.blade.php line 23](resources/views/crm.blade.php#L23). مع نمو البيانات، عدد الصفوف المحمّلة ينمو مضاعف. مع 100 عميل × 5 مشاريع × 28 مهمة = 14,000 صف.

### 18. **`Dashboard` spark query** ([dashboard.blade.php line 19-22](resources/views/dashboard.blade.php#L19-L22))
يستخدم `selectRaw('DATE(created_at) d')` — MySQL-specific. لا timezone handling. خاصية صغيرة، لن تقطع شي لكن غير محمولة.

---

## 🟢 ملاحظات تنظيف / convention (Low)

### 19. **اسم الـ Model بحرف صغير**: `App\Models\client` (لا `Client`)
[client.php](app/Models/client.php) — مخالف لـ PSR-12. يعمل لأن PHP case-insensitive للـ class names في معظم الأماكن، لكن مستخدم بـ `use App\Models\client as ClientModel` في العديد من الـ views للالتفاف على القبح.

### 20. **`Tsr.KPI` field بحرف كبير**
حقل عمود في الـ DB اسمه `KPI` حرفياً. Eloquent يعمل لكن مخالف للـ snake_case convention.

### 21. **`config/factors.php` تعليق stale**
السطر 67: `× TSR.factor          (column H, defaults to 1.0)` — صحيح، لكن السطر 73 يقول "Task-level case (edit/redesign) is intentionally NOT in this formula" — **متناقض** مع الكود الحالي (الكود يضرب بـ case factor).

### 22. **`User::syncRoleList` بدون transaction**
[User.php line 81-98](app/Models/User.php#L81-L98). يحفظ primary role، ثم يحذف secondaries، ثم ينشئ جدد. إن فشلت العملية في المنتصف، الـ user يبقى بـ primary فقط وبدون secondaries.

### 23. **`TaskCaseRequest::reject` بدون transaction** بينما `approve` يحتوي
[TaskCaseRequest.php line 72-86](app/Models/TaskCaseRequest.php#L72-L86). غير متسق. الـ reject لا يكاسكيد فالأثر صغير لكن style.

### 24. **`Project::saving` snap-to-hold يطلق على كل save**
[Project.php line 47-61](app/Models/Project.php#L47-L61). يفحص `$needsWorkflow` ثم يستعلم `Workflow::where(...)->exists()`. لكل save (حتى تعديل اسم)، استعلام إضافي. لمشاريع كثيرة تُحفظ في batch، overhead.

### 25. **عدم وجود i18n** — كل النصوص في الـ views إنجليزية، الفِرم عمانية ناطقة بالعربية. لا helpers لـ ar/en switching. الـ tooltips، error messages، badge labels كلها إنجليزية.

### 26. **`Sheet.blade.php` يبني الـ delay_to_task_ratio يدوياً في JS** ([line 856-867](resources/views/sheet.blade.php#L856-L867))
صيغة منسوخة من الـ server-side `TaskScheduler::delayToTaskRatio`. تكرار logic. لو غيّرنا حساب T في PHP، يجب نتذكر تحديث JS أيضاً.

### 27. **`WorkflowTask::booted` تشغل query في `creating` hook**
[line 70](app/Models/WorkflowTask.php#L70): `$task->workflow()->with('project.client')->first()` — قبل أن يدخل الـ task في الـ DB، يحاول جلب workflow. إذا workflow_id ليس على الـ task بعد، تستعيد null وتفلت. لو موجود، إجابة فورية. مقبول لكن heavy-ish لكل create.

### 28. **`Subtask::updating` hook يصمت expected_hours إذا تم تعديله يدوياً**
[Subtask.php line 54-62](app/Models/Subtask.php#L54-L62). API caller يضع `expected_hours=5` → hook يستبدله بـ `parent/count`. شفاف لكن مفاجئ.

### 29. **`payments.blade.php` JS يضع `task_id` في الـ draft**
بعد add الـ payment، يستدعي `PATCH /tasks/{id}` بـ `{employee_status: 'done'}`. لكن لو الـ PATCH فشل (مثلاً MockedTask)، الـ payment موجود بدون إغلاق المهمة. لا rollback. (best-effort بالفعل، موضح في comment).

### 30. **`'unused' use statements`** في عدة controllers — تنظيف بسيط.

---

## 📊 جدول تلخيصي

| فئة | 🔴 حرج | 🟠 هام | 🟡 أداء | 🟢 تنظيف |
|---|---|---|---|---|
| Auth/security | 1, 4 | 10 | — | — |
| Data integrity | 2, 3 | 6, 7, 8 | — | 22, 23 |
| Business logic | — | 9, 11 | — | 27, 28 |
| Performance | — | 12 | 13, 14, 15, 16, 17, 18 | 24 |
| Documentation | — | 5 | — | 21 |
| Convention | — | — | — | 19, 20, 25, 26, 29, 30 |

---

## أوصي بالترتيب الزمني للإصلاح

**موجة 1 — سد ثغرات أمنية وبيانات (يوم واحد):**
1. أضف auth gates لـ index/show على Projects/Clients/Tsrs/Workflows/Templates
2. إصلاح old-assignee queue recompute
3. إصلاح syncFromTemplate يفتح المهام بدون فحص prereqs
4. rate limiting على /login

**موجة 2 — أخطاء منطقية (نصف يوم):**
5. توثيق وارقام الـ case factor في tooltip + config comment
6. refreshCompletion لا يكتمل workflows فارغة
7. isReady يقبل 'skipped' كـ done
8. TaskCaseRequest::approve يعيد فتح المهمة بالكامل لا الـ employee_status فقط
9. role validation في `assigned_to`

**موجة 3 — تحسينات أداء (ساعتان):**
10. eager loading في CRM page
11. batch loading في TsrController::reparentLiveSubtasks
12. تقليل cascade syncs في WorkflowTemplateTask

**موجة 4 — تنظيف (متى ما توفر وقت):**
13. transactions في User::syncRoleList و TaskCaseRequest::reject
14. حذف unused imports
15. إعادة تسمية `client` إلى `Client` (تتطلب تحديث 13+ مكان)
16. إضافة i18n لو الفِرم تحتاج عربية

---

## أرقام نهائية

- **130 اختبار** كلها تنجح
- **400 assertion** يغطون KPI، scheduler، cascade، seeders
- **30 migration** متسلسلة بدون gaps
- **~12,665 سطر** كود (PHP + Blade)
- **0 syntax errors** عبر `php -l` على كل الملفات المعدلة في المراجعة
- **3 جداول مالية فقط** (`payments` + المخطط الموسع في accounting_enhance.md للمستقبل)

النظام في حالة **production-ready** للاستخدام الداخلي. الأعطال الحرجة عددها 4، كلها قابلة للإصلاح في يوم واحد. الباقي تحسينات وليس عيوب blocking.

---

# الجولة الثانية — قراءة معمّقة بعد تنفيذ الـ 17 إصلاح

> تاريخ: 2026-05-25 · بعد تطبيق كل الـ Waves الأربع
> 130/130 اختبار ينجح في كل مرحلة

## ما أصلحت أثناء القراءة الثانية مباشرة

### ✅ A1 — `projects.blade.php` heavy eager-load
نفس نمط CRM المُصلَح سابقاً، بقي في `projects.blade.php`. استبدلت `Project::with('client', 'workflow.tasks')` بـ aggregate query keyed by project_id + eager-load خفيف للـ client/workflow shell فقط. وفّر ~2,800 row load لـ 100 مشروع × 28 مهمة.

### ✅ A2 — `Workflow::syncFromTemplate` premature open (Wave 1.3 partial)
الـ Wave 1.3 الأصلي بدّل status من 'open' إلى 'locked' وأضاف `openIfReady` بعد DAG sync. **لكن** الـ `WorkflowTask::created` hook يُطلق `openIfReady` فوراً عند الـ create، قبل ضبط الـ DAG → ممكن يفتح المهمة بناءً على الـ sequential fallback (المهمة السابقة done) بينما الـ DAG الحقيقي يقول لا.

**الإصلاح:** قبل `openIfReady` النهائي، أعدت المهام المضافة إلى `'locked'` لو كانت `'open'/'in_progress'`، ثم استدعيت `openIfReady` على أساس الـ DAG الكامل.

### ✅ A5 — `topDelayedTasks` docstring mismatch
الـ docstring كان يقول "25 worst-delayed open or in-progress" لكن الـ filter يشمل `'done'` أيضاً. عدّلت الـ docstring يشرح القرار: done مدرج عمداً لمراجعة "وين انزلق التسليم؟" حتى لو المهمة خرجت من الطابور.

## فجوات جديدة لم تُصلَح (للجولة القادمة)

### 🟠 HIGH — Reports performance

#### A3 — `ReportController::tsrOverruns` يحمّل كل المهام المكتملة عبر التاريخ
```php
$completed = WorkflowTask::query()
    ->whereNotNull('tsr_id')
    ->where('status', 'done')
    ->get(['id', 'tsr_id', 'case', 'delay_working_days'])
    ->groupBy('tsr_id');
```
لا حدود زمنية. شركة عمرها 5 سنوات تحمّل عشرات الآلاف من الصفوف لكل عرض لصفحة Reports.
**الإصلاح المقترح:** قيّد بـ `$range['from']` و `$range['to']` كباقي الميثودز، أو استخدم `selectRaw` + `groupBy('tsr_id')` بدل تحميل الصفوف.

#### A4 — `ReportController::employeePerformance` يحمّل كل المهام
نفس النمط: `WorkflowTask::query()->...->get()` ثم `groupBy('assigned_to')` في الذاكرة. غير محدود زمنياً ولا مفهرس.

#### B1 — `ReportController::projectHealth` eager-load ثلاثي
```php
Project::query()
    ->whereIn('status', ['in_progress', 'issues', 'hold'])
    ->with(['client:id,name', 'workflow.tasks:id,...'])
```
يحمل كل tasks لكل مشروع نشط لمجرد عدّ done/total/max_delay. الحل: نفس pattern fix الـ CRM/projects.

### 🟡 MEDIUM

#### B2 — Frontend لا يمنع `area=0`
[projects.blade.php JS line 401](resources/views/projects.blade.php#L401) `Object.fromEntries(... .filter(...))` يقبل `area: 0` ويرسله للسيرفر، الذي يرفض بـ 422. UX سيء — المستخدم يكتشف بعد submit.

#### B3 — Dashboard sparkline + ReportController throughput يستخدمون `selectRaw('DATE(...)')`
MySQL-specific. لو حول الـ DB لـ PostgreSQL/SQLite، يكسر. الحل: استخدم Carbon-side bucketing.

### 🟢 LOW

#### C1 — `UserController::resetPassword` لا يُخطر المستخدم
admin يعيد تعيين كلمة سر مستخدم، المستخدم لا يعرف. الحل: notification ينبهه التغيير حصل في تاريخ X من admin Y.

#### C2 — لا حماية من "كل الـ admins blocked"
لو admin يحظر admin آخر، ثم يحظر نفسه (اللي مرفوض حالياً ✓)، أو إذا حد عدّل DB يدوياً → السيستم يصبح بدون admin قادر يدير الـ users. الحل: قاعدة "آخر admin غير محظور لا يمكن حظره" + endpoint طوارئ.

#### C3 — Login form `submitting=true` لا يحمي ضد JS-disabled
JavaScript-only لمنع double-submit. حماية إضافية: middleware throttle (موجود بعد Wave 1.4) يكفي، لكن لو JS disabled العميل يرى تجربة سيئة.

#### C4 — Login form `capsLock` متغير ميت
[login.blade.php line 226-227](resources/views/auth/login.blade.php#L226-L227): `capsLock: false,` معرّف بدون أي listener يحدّثه. ميزة غير مكتملة. أحذفه أو فعّله.

#### C5 — لا audit log عام
أي تعديل حساس (user delete, payment edit, role change، template edit) لا يُسجّل خارج `updated_at`. لو حصل خطأ، صعب تتبع من فعل ماذا متى. الحل: جدول `activity_log` يكتب hooks model.

#### C6 — Hooks ordering يحتاج توثيق
المنطق المعقد في `WorkflowTask` (creating + created + updating + updated + saved) يعتمد على ترتيب الـ Eloquent events. تغيير صغير في hook قد يكسر cascade. مفيد توثيق رسم: "أي hook يفعل ماذا، ومتى."

#### C7 — `Tsr.KPI` يبقى حقل غير مستخدم
الـ DB column موجود (fillable + casts) لكن لا يُقرأ أبداً. خداع للمطور القادم. حذفه يحتاج migration؛ الأقل ضرراً: تعليق توضيحي على `Tsr.php`.

#### C8 — لا تنبيه على `assigned_to=null` بعد حذف user
`workflow_tasks.assigned_to` بـ `nullOnDelete`. حذف user → كل مهامه تصبح unassigned **بدون إشعار** لأحد. الـ admin يكتشف لاحقاً.

## ملاحظات إيجابية إضافية (لم تُذكَر في الجولة الأولى)

✅ **CSRF متسق** — كل form POST يحمل `@csrf`. كل JS fetch يحمل `X-CSRF-TOKEN`.
✅ **Login page لا يكشف بيانات** — pre-auth صفر معلومات (no project count, employee names, etc).
✅ **Self-review guard** يحمي من PM/admin يوافق على طلب نفسه.
✅ **Idempotent operations** — `markReceived` على دفعة مستلمة بالفعل، `Workflow::start` على workflow بدأ، كلها no-op.
✅ **Anti-double-submit** — `_deleting` flag على projects، `submitting` على login، `busy` map على approvals.
✅ **Notification scoping** — كل query على notifications من خلال `Auth::user()->notifications()`. لا يمكن الوصول لإشعار مستخدم آخر حتى لو عرف الـ id.
✅ **Toast escape HTML** — `escapeHtml()` في layout يحمي من XSS عبر notification messages.
✅ **Raw SQL آمن** — كل `whereRaw` و `selectRaw` يستخدمون bound parameters أو string literals، لا concatenation للـ user input.

## النتيجة الإجمالية

| الفئة | الجولة الأولى | الجولة الثانية (جديد) |
|---|---|---|
| 🔴 Critical | 4 (مُصلَحة) | 0 |
| 🟠 High | 7 (مُصلَحة) | 3 (A1✅ A2✅ A5✅ مُصلَحة هنا · A3 A4 B1 معلّقة) |
| 🟡 Medium | 6 (مُصلَح 3) | 2 (B2 B3 معلّقة) |
| 🟢 Low | 12 (مُصلَح 4) | 8 (C1–C8 معلّقة) |

**إجمالي الإصلاحات المنفذة حتى الآن: 20** (17 من الجولة الأولى + 3 من الثانية)
**المعلّق: 13** (كلها low-to-medium impact، لا critical)

النظام أكثر استقراراً الآن. الفجوات المتبقية تنويعات أو تحسينات، لا أعطال blocking.
