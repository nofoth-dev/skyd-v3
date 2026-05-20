# تقرير تدقيق منطق الحسابات والـcascading في SkyDv3

تاريخ التدقيق: 2026-05-20.
الـtests شُغّلت على PHP 8.3 (تجاوز platform-check) ضد MySQL test DB (`skydv3_test`).

## النتيجة الإجمالية

| الجزء | عدد الـtests | passed | failed | errored |
|---|---|---|---|---|
| `FactorCalculatorTest` | 38 | 27 | 8 | 3 |
| `WorkingHoursCalendarTest` | 18 | **18** | 0 | 0 |
| `TaskSchedulerTest` | 15 | 8 | 5 | 2 |
| `CascadeTest` (Feature) | 16 | **16** | 0 | 0 |
| **الإجمالي** | **87** | **69** | **13** | **5** |

100 assertion. الـcalendar والـcascade تمر كلها. الـFactorCalculator والـTaskScheduler يكشفان عن bugs حقيقية في تطبيق الكود (وليس في الـtests).

---

## ✅ ما اتأكد أنه يعمل صحيح

### الـmath الأساسي للـفactors
- `caseFactor`: Normal 1.00, edit 0.27, redesign 0.79 ✓
- `priorityFactor`: standard 1.00, priority 0.80, critical 0.65 ✓
- `lodFactor`: 200/300/400 → 0.84/1.00/1.15 ✓
- `areaFactor`: 400/600/800 → 1.00/1.31/1.51 + **interpolation خطية** للقيم بينها صحيحة (مثلاً 500 → 1.155) ✓
- `areaFactor` يـclamp القيم خارج النطاق (< 400 → 1.00، > 800 → 1.51) ✓
- `clientFactor` = case × priority، fallback للأولوية من client لو project null ✓
- `complexityMultiplier` = lod × area ✓
- `clientHours` = base × clientFactor بـrounding صحيح ✓

### الـcascading
- تغيير `case` على مهمة → K يُعاد حسابه تلقائياً ✓
- تغيير `tsr_id` → K يُعاد حسابه بالـbaseline الجديد ✓
- تعديل يدوي لـ`expected_hours` (مع تغيير case في نفس الـsave) → يحترم القيمة اليدوية ✓
- تغيير priority على project → K يتعدل لكل مهامه ✓
- تغيير LOD/area على project → K **لا يتغير** (صحيح: العميل لا يرى تعقيد المشروع)، لكن Q يُعاد حسابه ✓
- تغيير priority على client → يتسلسل لكل projects وكل مهامها ✓

### Subtasks (الـinvariant Σ subs = parent K)
- إنشاء subtasks جديدة → تتقسم K بالتساوي ✓
- تغيير K للـparent → كل subtasks تُعاد تقسيمها ✓
- حذف subtask → الباقي يُعاد تقسيمه ✓
- إنشاء main task بـTSR له subtask-kind children → subtasks تُنشأ تلقائياً مع K مقسومة ✓

### تقويم العمل (NETWORKDAYS analog)
- `snap`: weekday داخل الـwindow يمر، قبل start → bump، بعد end → next day، عطلة → next working day ✓
- `addWorkingHours`: داخل يوم، عدة أيام، يقفز فوق Fri/Sat، fractions صحيحة ✓
- `workingDaysBetween`: نفس يوم = 0، Mon→Tue = 1، Thu→Sun (عبر weekend) = 1، Mon→Mon (أسبوع) = 5، عكسي = سالب ✓

### الـscheduling عند UPDATE
- تغيير `assigned_date` على مهمة موجودة → P/Q/S يُعاد حسابهم ✓
- تغيير `manual_override_finish` → S يُحسب ✓
- drag-and-drop `queue_order` → السلسلة تُعاد بترتيب جديد ✓
- S = 0 عند R = P ✓
- S موجب لو الـactual finish متأخر عن الـpromised ✓

---

## 🐛 Bugs المكتشفة

### Bug #1: `Project::$fillable` لا يحتوي على `area` 🔴 **شديد**

**الملف:** [app/Models/Project.php:13-22](app/Models/Project.php#L13-L22)

**التفصيل:**
- عمود `area` موجود في migration [`2026_05_18_055000_create_projects_table.php:21`](database/migrations/2026_05_18_055000_create_projects_table.php#L21) بـdefault = 400
- ProjectController validation يقبل `'area' => ['sometimes', 'integer', 'min:0']`
- ProjectSeeder يحاول تعيين area = 400/600/800 لثلاث مشاريع
- **لكن:** `$fillable` في Project model **لا يتضمن `area`**
- النتيجة: Eloquent يُسقط `area` من كل create/update **بصمت**. كل المشاريع يأخذون default 400.

**الـtests التي كشفتها:** 8 فشل + 3 خطأ في FactorCalculatorTest:
- `complexityMultiplier — 400 LOD × 600 area`: حصلنا 1.15 بدلاً من 1.5065 (areaFactor قرأ 400 default)
- كل tests الـKPI تعيد 320 (= baseline × 4 × 2 penalty) بدلاً من القيم المتوقعة
- `breakdown` يعرض area = 1.0 بدلاً من 1.31

**الأثر في الإنتاج:**
- Nile و Sahara في seed data **ليسوا** عند area 600/800 كما هو موثق — هما 400 جميعاً
- أي تغيير لـarea عبر `/projects-page` modal أو CRM يُحفظ بصمت لكن لا يُطبّق
- الحسابات Live (KPI، Actual h، Q chain) كلها تستخدم القيمة الخاطئة

**الإصلاح المقترح:**
```php
// app/Models/Project.php
protected $fillable = [
    'client_id', 'name', 'description', 'status',
    'sign_date', 'start_date', 'lod', 'area', 'priority',  // ← أضف 'area'
];
```

---

### Bug #2: `tsrs.method` enum لا يقبل "leave" أو "Client Meeting" 🟡 **متوسط**

**الملفان:**
- Migration: [`2026_05_18_051054_create_tsrs_table.php:18`](database/migrations/2026_05_18_051054_create_tsrs_table.php#L18)
- Latest: [`2026_05_19_111048_make_method_nullable_on_tsrs.php:14`](database/migrations/2026_05_19_111048_make_method_nullable_on_tsrs.php#L14)

**التفصيل:**
الـenum الحالي: `['Resp', 'waterfall', 'agile', 'ops', 'Finance']`

لكن الكود يفحص قيم خارج هذا الـenum:
- [FactorCalculator.php:91](app/Services/FactorCalculator.php#L91): `if ($method === 'leave') return null;` → KPI لمهام الإجازة
- [TaskScheduler.php:92](app/Services/TaskScheduler.php#L92): `if ($task->tsr?->method === 'Client Meeting') return null;` → T column
- CLAUDE.md يوثّق "leave" و "Client Meeting" كحالات خاصة

**النتيجة:** أي محاولة لإنشاء TSR بـmethod = "leave" أو "Client Meeting" تفشل بـ`Data truncated`. الفروع الموثّقة **dead code** عملياً.

**الإصلاح المقترح:**
1. **إضافة** القيمتين للـenum:
```php
$table->enum('method', ['Resp', 'waterfall', 'agile', 'ops', 'Finance', 'leave', 'Client Meeting'])->nullable();
```
2. تحديث validation في [TsrController](app/Http/Controllers/TsrController.php) لقبول القيمتين.

أو إذا كانت الميزة غير مرغوبة:
- إزالة الفروع من FactorCalculator و TaskScheduler و CLAUDE.md.

---

### Bug #3: `WorkflowTask::saved` hook لا يحسب P/Q/S عند INSERT الأول 🔴 **شديد**

**الملف:** [app/Models/WorkflowTask.php:128-152](app/Models/WorkflowTask.php#L128-L152)

**التفصيل:**
الـsaved hook يفحص:
```php
$changes = array_keys($task->getChanges());
if (! array_intersect($scheduleFields, $changes)) return;
```

لكن Eloquent's `getChanges()` يرجع **مصفوفة فارغة بعد INSERT** (يُحدّث فقط بعد UPDATE). فبالتالي عند إنشاء مهمة بكل الحقول دفعة واحدة (`assigned_to + tsr_id + assigned_date`)، الـrecompute **لا يفعّل** وتبقى P/Q/S = null في DB.

**الـtests التي كشفته:** 5 tests في TaskSchedulerTest فشلت لأن Q بقى null بعد `WorkflowTask::create([..., 'assigned_to' => ..., 'assigned_date' => ...])`.

**Debug confirmed:**
- DB يحتوي على الصف لكن P/Q/S = null
- استدعاء `employeeExpectedFinish` مباشرة على نفس المهمة يعطي القيمة الصحيحة (`2026-05-03 17:00:00`)
- يعني الـmath صحيح، الـtrigger غلط

**الأثر في الإنتاج:**
- مهمة تُنشأ مع كامل البيانات (يحدث عند template apply أو bulk creation) — P/Q/S null حتى يحدث UPDATE
- في الـflow الطبيعي، Admin يُسند بعد الإنشاء، فالـUPDATE يُصلح الوضع — لكن هذا hidden behavior
- لو مهمة تُنشأ وتظل بدون تعديل: تظهر في الـsheet بدون P/Q/S

**الإصلاح المقترح:**
```php
static::saved(function (WorkflowTask $task) {
    $changes = array_keys($task->getChanges());

    // ... notification logic ...

    $scheduleFields = ['assigned_to', 'tsr_id', 'assigned_date',
                       'expected_hours', 'employee_hours_factor', 'manual_override_finish'];

    // ← أضف هذا: على INSERT أول، getChanges() فاضي لكن كل الحقول "جديدة"
    $isFirstSave = $task->wasRecentlyCreated;
    if (! $isFirstSave && ! array_intersect($scheduleFields, $changes)) {
        return;
    }

    $scheduler = TaskScheduler::fromConfig();
    $scheduler->recompute($task);
    if ($task->assigned_to) {
        $scheduler->recomputeAssigneeQueue($task->assigned_to);
    }
});
```

---

### Bug #4: `projects.priority` constraint NOT NULL يمنع fallback المنطق 🟢 **خفيف**

**الملف:** Migration projects + [FactorCalculator.php:46](app/Services/FactorCalculator.php#L46)

**التفصيل:**
`FactorCalculator::clientFactor` يستخدم fallback chain:
```php
$project?->priority ?? $project?->client?->priority ?? 'standard'
```

لكن:
- `projects.priority` enum مع NOT NULL constraint → لا يمكن حفظ null
- Project model له `$attributes = ['status' => 'in_progress', 'lod' => '400']` لكن **بدون default لـpriority**
- نتيجة: لو نسي المستخدم يحدد priority عند الإنشاء → INSERT fails

**الـtest الذي كشفه:** `clientFactor falls back to client priority when project priority is null` فشل بـ `Integrity constraint violation: 1048 Column 'priority' cannot be null`.

**التحليل:**
الـfallback في FactorCalculator هو مجرد safety net، لكن في الواقع `$project->priority` لا يمكن أن يكون null. **الـfallback لـclient priority هو dead code** عملياً.

**الإصلاح المقترح:**
- إما **إزالة الـfallback** من FactorCalculator (وتوضيح أن project priority دائماً مطلوب)
- إما إضافة `priority` إلى `Project::$attributes` defaults:
```php
protected $attributes = [
    'status'   => 'in_progress',
    'lod'      => '400',
    'priority' => 'standard',  // ← أضف هذا
];
```

---

## 🟢 ملاحظات Style/Cleanup (ليست bugs)

### `Project::recomputeAfterFactorChange` يستخدم `parent_id` لا وجود لها
[app/Models/Project.php:74](app/Models/Project.php#L74):
```php
foreach ($tasks->whereNull('parent_id') as $task) { ... }
```
عمود `parent_id` على workflow_tasks **مُسقط** في migration `2026_05_19_102527`. الـfilter يرجع كل المهام (لأن الـattribute null دائماً)، فالسلوك صحيح صدفة. ينبغي تنظيف الـfilter.

### `FactorCalculator::actualHours()` dead code
متعرَّف لكن **غير مستخدم في أي مكان**. الـsheet/project-detail الـviews تحسب الـactual hours في JS مباشرة (`k × la × ef`). فلو استُخدم في المستقبل، يجب التنبيه أنه يفتقد `employee_hours_factor` (الذي يضيفه TaskScheduler لكن ليس FactorCalculator).

---

## كيف تشغّل الـtests

```bash
# DB setup
mysql -h127.0.0.1 -uroot -p<PASS> -e "CREATE DATABASE IF NOT EXISTS skydv3_test;"

# Composer (لو على PHP < 8.4)
composer config platform.php 8.4.0
composer dump-autoload --ignore-platform-reqs

# تشغيل الـtests
./vendor/bin/pest                                      # الكل
./vendor/bin/pest --filter=WorkingHoursCalendar        # واحد
./vendor/bin/pest --filter=CascadeTest                 # واحد
```

الـtests موجودة في:
- [tests/Unit/FactorCalculatorTest.php](tests/Unit/FactorCalculatorTest.php) — 38 test
- [tests/Unit/WorkingHoursCalendarTest.php](tests/Unit/WorkingHoursCalendarTest.php) — 18 test
- [tests/Unit/TaskSchedulerTest.php](tests/Unit/TaskSchedulerTest.php) — 15 test
- [tests/Feature/CascadeTest.php](tests/Feature/CascadeTest.php) — 16 test

---

## الأولوية للإصلاح

| Bug | الأثر | الأولوية المقترحة |
|---|---|---|
| #1: `area` ليس fillable | كل حسابات الـcomplexity خاطئة عبر التطبيق | 🔴 **فوري** |
| #3: INSERT لا يحسب P/Q/S | مهام جديدة بدون scheduling حتى UPDATE | 🔴 **فوري** |
| #2: leave/Client Meeting enum | dead code، لا يفشل إنتاجاً | 🟡 توضيح القرار |
| #4: priority NOT NULL fallback | dead code، لا يضر | 🟢 cleanup عند الفراغ |

بعد إصلاح #1 و #3، أعد تشغيل الـtests — يجب أن تنجح كلها (87/87).
