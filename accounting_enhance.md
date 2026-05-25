# تحسينات النظام المحاسبي — خطة دمج غير هدّامة

> ملف توثيقي. لا كود يُكتب من هذه القراءة — فقط مرجع للنقاش والتنفيذ المستقبلي.
> تاريخ: 2026-05-25
>
> **حالة التنفيذ (2026-05-25):** المراحل 1–7 و 9 و 11 ✅ منفّذة. المرحلة 8 (Expenses) و 10 (PDF) مؤجّلتان عمداً — راجع التفاصيل أسفل كل مرحلة.

---

## القسم الأول — الفجوات المنطقية في المحاسبي الحالي

النموذج الحالي للمدفوعات (`payments` table + `PaymentController` + `Project::paymentTotals`) يغطي السيناريو الأساسي: "صف لكل قسط، استلام، تجميع". هذه هي الفجوات بترتيب الأهمية المحاسبية.

### 🔴 فجوات أساسية في النموذج (data integrity)

#### 1. لا توجد قيمة عقد إجمالية للمشروع
- مجموع `payments.amount` يفترض أنه = قيمة العقد، لكن لا يوجد رقم مرجعي.
- لو المحاسب أخطأ في رقم instalment، لا شيء يكتشف الانحراف.
- **الناقص:** `projects.contract_value` + validation `sum(payments) ≤ contract_value`.

#### 2. لا توجد دفعات جزئية
- صف واحد = دفعة واحدة. لو العميل دفع 5,000 من instalment قيمته 10,000، الحل الوحيد حذف وتقسيم يدوي.
- **الناقص:** `received_amount` منفصل عن `amount` المطلوب + status (pending / partial / paid).

#### 3. لا توجد طريقة دفع ولا رقم مرجعي
- العملية الحالية: تاريخ + شخص + ملاحظات حرة فقط.
- **الناقص:**
  - `payment_method` (cash / bank_transfer / cheque / credit_card / other)
  - `reference_number` (رقم الحوالة، رقم الشيك، transaction ID)
  - `receipt_number` (رقم الإيصال الصادر للعميل)
- بدونها لا يمكن reconciliation مع كشف البنك ولا مراجعة خارجية.

#### 4. لا يوجد VAT (ضريبة القيمة المضافة)
- عُمان تطبق ضريبة 5%. حالياً `amount` رقم واحد بدون فصل.
- **الناقص:** `vat_rate`, `vat_amount`, `net_amount`, `gross_amount` — لازم للتقرير الضريبي للهيئة العامة.

### 🟠 فجوات audit / تكامل سجلات

#### 5. لا يوجد سجل تعديلات
- تغيير المبلغ من 10,000 إلى 9,000: الأصل ضائع. Eloquent يحدّث `updated_at` فقط.
- للأرقام المالية هذا خطر — لا يمكن إثبات أن الرقم لم يُعبث به.
- **الناقص:** `payment_history` جدول مستقل أو حقول inline (`original_amount`, `last_edited_by`, `change_reason`).

#### 6. لا توجد immutability بعد الاستلام
- بعد `received_at` المحاسب لا يزال قادر يعدّل `amount` بحرية.
- محاسبياً: الدفعة المستلمة المسجّلة يجب ألا تتغير إلا عبر "adjustment row" صريحة.
- **الناقص:** قاعدة "received → frozen، التغييرات تمر عبر adjustments".

#### 7. لا توجد استرجاعات / عكسيات (refunds)
- ارتداد شيك أو استرجاع: الحل الوحيد حالياً مسح `received_at` (وتُمسح بصمة المستلم معها).
- يختفي السجل الأصلي تماماً — كأن الدفعة لم تحدث.
- **الناقص:** `refund_of_payment_id` + مبلغ سالب، أو جدول reversal منفصل.

### 🟡 فجوات عملية محاسبية

#### 8. لا يوجد كشف overdue
- `due_date` مخزن لكن لا يُقارن بـ today في أي مكان.
- لو دفعة فاتت تاريخها وما استُلمت — لا تنبيه. المحاسب يبحث يدوياً.
- **الناقص:** بطاقة "Overdue: N" + `Payment::isOverdue()` accessor.

#### 9. لا يوجد AR aging report
- أداة محاسبية أساسية: "كم مستحق ومن كم يوم؟" buckets 0–30 / 30–60 / 60–90 / 90+.
- **الناقص:** صفحة في `/reports` أو ضمن `/payments-page` تعرض هذا التوزيع.

#### 10. لا يوجد cash flow report
- "شهر 5 استلمنا X، شهر 6 متوقع Y". الـ portfolio totals الحالية لا تفصل زمنياً.
- **الناقص:** تقرير شهري/فصلي للـ received vs expected.

#### 11. لا يوجد تقرير لكل عميل
- العميل الواحد قد يكون له عدة مشاريع. لا يوجد view يجمع: "العميل X — مدفوع 30,000، باقي 20,000 عبر مشروعين".
- **الناقص:** صفحة client-financials أو tab على صفحة العميل.

#### 12. صفحة Reports لا تحوي تقارير مالية
- `/reports` تعرض KPI/delays فقط. المحاسب ممنوع من Reports أصلاً.
- **الناقص:** صفحة تقارير مالية مستقلة للمحاسب.

### 🟢 فجوات في الـ workflow / business logic

#### 13. Project status = done و financialStatus = paid منفصلان تماماً
- مشروع ممكن `status = 'done'` بدون استلام أي مبلغ. لا تحذير، لا حظر.
- منطقياً: مشروع تم تسليمه ولم يُحصّل = "delivered, not paid" — حالة شرعية لكن يجب أن تظهر.
- **الناقص:** حالة وسيطة "delivered_unpaid" أو تحذير في UI لو المشروع `done` والـ financialStatus ≠ `paid`.

#### 14. TSRs `Won Contract - 100 / 66 / 33` بلا منطق
- المعاني الواضحة: "33% على التوقيع، 66% على المايلستون، 100% على التسليم".
- السيستم يعاملها كأي Finance task. الـ percent ليس مربوط بـ `contract_value` (الذي ما هو موجود أصلاً → الفجوة #1).
- **الناقص:** ربط TSR Finance بـ نسبة من قيمة المشروع، إنشاء payment تلقائي بالمبلغ الصحيح.

#### 15. التزامن task ↔ payment افتراض 1:1
- `prefillFromTask` يفترض أن مهمة "2nd Payment" = instalment واحد.
- لو المهمة الواحدة ترتبط بدفعتين فعليتين، النموذج ينكسر.
- **الناقص:** علاقة many-to-one (عدة payments لمهمة واحدة) مع `payments.workflow_task_id` FK اختياري.

#### 16. الإدارة لا تُخطر لما المحاسب يكمل
- المحاسب يضع `employee_status='done'` على payment task. الإدارة لازم تضغط "Mark phase done" لفتح اللي بعدها.
- لا إشعار للإدارة يقول "المحاسب خلّص جانبه، اقفل المهمة".
- **الناقص:** إشعار `TaskReadyToCloseNotification` لـ admin/PM.

#### 17. التعيين الافتراضي لمهام الدفع غير منطقي
- في WorkflowSeeder تعيّن المهام round-robin، فمهمة Payment قد تذهب لمهندس.
- المهندس لا يفعل شي للـ payment — العمل عند المحاسب.
- **الناقص:** قاعدة auto-assign لمهام Finance/Payment → المحاسب تلقائياً عند `applyToProject`.

### 🔵 فجوات شاملة

#### 18. لا يوجد مصاريف (expenses) — السيستم نصف دفتر فقط
- السيستم يتتبع money IN فقط. أي محاسبة حقيقية تحتاج money OUT:
  - رواتب الموظفين
  - مدفوعات للمقاولين/الموردين
  - مصاريف المكتب
- بدون مصاريف، لا يوجد P&L ولا net profit لكل مشروع.
- **الناقص:** جدول `expenses` (project_id nullable, category, amount, paid_at, paid_to).

#### 19. Multi-currency غير متعامل معه
- `currency char(3) default OMR` موجود لكن:
  - لا قائمة عملات مسموحة
  - لو مشروع بـ USD وآخر بـ OMR، الـ totals تجمعهم كأنهم نفس الوحدة (خطأ خطير)
  - لا exchange rate snapshot للتاريخ
- **الناقص:** إما حصر العملة على OMR (إزالة الحقل من الـ UI)، أو دعم FX كامل.

#### 20. لا يوجد receipt/invoice generation
- لما يُستلم payment، لا يولّد PDF receipt للعميل.
- **الناقص:** generate receipt + رابط ينزّله/يرسله للعميل.

---

## القسم الثاني — فلسفة الدمج (Additive, Non-Breaking)

كل التعديلات تتبع 3 قواعد:

1. **حقول جديدة nullable مع defaults** — البيانات القديمة تبقى تشتغل، الـ migrations forward-only.
2. **جداول جديدة بـ FK** — تربط مع `payments` الحالي بدون لمسه. الـ relations نضيفها على Model، لا نعيد تصميم الـ schema.
3. **UI جديد كصفحات/أقسام منفصلة** — الـ `/payments-page` الحالي يبقى كما هو، نضيف tabs أو صفحات جانبية للوظائف الجديدة.

**النتيجة:** المحاسب في يوم تشغيل التحديث يكمل سير عمله الحالي بدون تغيير، والميزات الجديدة تظهر له تدريجياً.

---

## القسم الثالث — خطة المراحل

### المرحلة 1️⃣ — تأسيس بدون تغيير سلوكي ✅ DONE

أعمدة جديدة nullable + defaults آمنة. لا UI، لا منطق جديد.

> ✅ migration: `2026_05_25_180000_accounting_phase1_foundation.php` — كل الحقول مضافة. `Payment::$fillable` و `Project::$fillable` محدّثان.

**Migration واحد يضيف:**

| جدول | عمود جديد | نوع | معنى |
|---|---|---|---|
| projects | `contract_value` | decimal(14,2) nullable | قيمة العقد الإجمالية |
| projects | `currency` | char(3) default 'OMR' | عملة المشروع |
| payments | `payment_method` | enum(cash,bank,cheque,card,other) nullable | طريقة الدفع |
| payments | `reference_number` | string(80) nullable | رقم الحوالة/الشيك |
| payments | `receipt_number` | string(80) nullable | رقم الإيصال الصادر |
| payments | `received_amount` | decimal(12,2) nullable | المستلم فعلياً (يدعم الدفع الجزئي) |
| payments | `vat_rate` | decimal(5,2) default 0 | نسبة الضريبة |
| payments | `last_edited_by_user_id` | FK nullable | آخر معدّل |

**ما يتغير في الكود:** صفر.

---

### المرحلة 2️⃣ — Overdue + AR aging ✅ DONE

استخدام بيانات موجودة (`due_date` + `received_at`). صفر migrations.

- `Payment::isOverdue()` و `Payment::daysOverdue()` accessors
- بطاقة "Overdue" في `/payments-page` تتحوّل rose عند > 0 وتربط بصفحة aging
- صفحة `/payments-page/aging` (route `payments.aging`) — buckets: Not yet due / 0–30 / 31–60 / 61–90 / 91+

**ما يتغير:** صفر. مجرد إضافات.

---

### المرحلة 3️⃣ — Audit log عبر ActivityLogger ✅ DONE

استُخدم جدول `activity_logs` الموجود بدل إنشاء `payment_history` منفصل (toolset أقل، Polymorphic subject_type/subject_id يكفي). `PaymentController::store/update/destroy/markReceived/storeAdjustment/destroyAdjustment` كلها تسجل عبر `ActivityLogger::log(action, $payment, diff, label)`.

UI: route `GET /payments/{payment}/history` يرجّع آخر 50 سطر. على صفحة `/payments-page` كل instalment row فيه pane "History" يستدعي `loadHistory(row, false)` تلقائياً عند الفتح ويعرض timeline (الـ action + actor + timestamp + diff `old → new` لكل حقل).

---

### المرحلة 4️⃣ — جدول `payment_adjustments` (refunds + discounts) ✅ DONE

```
payment_adjustments:
  - id
  - payment_id (FK)
  - type (enum: refund, discount, write_off)
  - amount (decimal، موجب)
  - reason (text)
  - created_by_user_id (FK)
  - created_at
```

`Project::paymentTotals` تُحدّث لتطرح adjustments من received.
UI: زر "+ adjustment" على كل صف payment.

---

### المرحلة 5️⃣ — Frozen after receipt ✅ DONE

`PaymentController::update` يفحص `received_at !== null` فإذا حقل من `amount/received_amount/vat_rate/currency/payment_method/reference_number/receipt_number` تغيّر فعلياً (no-op writes مسموحة) يرد 422 مع `frozen_fields[]`.

UI: كل input في detail panel فيه `:disabled="!canManage || row.is_frozen"` + tooltip "Use an adjustment instead".

---

### المرحلة 6️⃣ — VAT (5% عُمان) ✅ DONE

- `Payment::vatBreakdown()` يفصل gross → vat + net (VAT-inclusive حسب الممارسة العُمانية)
- نموذج إدخال instalment الجديد فيه `VAT %` (default 5)
- detail panel يعرض Gross / VAT / Net live (`vatOf(row)` / `netOf(row)` على Alpine)
- المرحلة لم تشمل تقرير VAT شهري مستقل — البيانات متاحة على كل صف لكن ما زال يحتاج صفحة تجميعية لاحقاً.

---

### المرحلة 7️⃣ — ربط Won Contract بـ contract_value ✅ DONE

عند تطبيق template يحتوي Won Contract - 33/66/100:
- إذا `project.contract_value` موجود → `WorkflowTask::autoCreateContractPayment()` يُنشئ payment تلقائي = (pct/100) × contract_value
- إذا غير موجود → كما الآن (TSR طبيعي، المحاسب يدخل القيمة)
- Regex `/Won\s+Contract\s*[-–—]?\s*(\d{1,3})/i` يلتقط النسبة من اسم الـ TSR

Hook في `WorkflowTask::created` يستدعيها بعد فحص `isFinancialTask()`.

---

### المرحلة 8️⃣ — Expenses (الجانب الخارج) ⏸ مؤجّلة

جدول جديد منفصل تماماً.

```
expenses:
  - id
  - project_id (FK nullable)  # عام لو null
  - category (enum: salary, contractor, supplier, office, other)
  - amount, currency, vat_rate
  - paid_at, paid_to (string)
  - reference_number, notes
  - created_by_user_id
```

UI: tab جديد "Expenses" بجانب "Payments" في الـ sidebar.
P&L report: `revenue (payments.received) − expenses` لكل مشروع.

> ⏸ مؤجّلة بقرار صريح — domain كبير جديد. الـ payments ledger يحاكي AR فقط حالياً.

---

### المرحلة 9️⃣ — تشديد التزامن بين status الإداري والمالي ✅ DONE

القاعدة الثانية فقط نُفّذت:

1. تحذير "delivered_unpaid" — مؤجّل، لم يُدمج بعد في UI Projects.
2. ✅ `WorkflowTask::notifyReadyToClose()` يُطلق `TaskReadyToCloseNotification` (kind: `task_ready_to_close`) للـ admin/PM لما `employee_status='done'` على مهمة financial. الإشعار يرسل المستخدم لصفحة project detail عبر bell routing في `layout.blade.php`.

---

### المرحلة 🔟 — Receipt generation (PDF) ⏸ مؤجّلة

أداة جانبية. زر "Generate receipt" على كل payment مستلم → ينزل PDF بتنسيق مرجعي.

> ⏸ مؤجّلة بقرار صريح — تحتاج مكتبة خارجية (Dompdf / Snappy). أُجلّت لميزة لاحقة.

---

### المرحلة 1️⃣1️⃣ — إعادة هيكلة `paymentTotals` + `financialStatus` ✅ DONE

`Project::paymentTotals` تستخدم `effectiveReceivedAmount()` (يأخذ `received_amount` إن وُجد، وإلا `amount`) ويطرح adjustments (`refund` من received، `discount`/`write_off` من billed).

`Project::financialStatus()` تعيد:
- `none` — لا instalments
- `pending` — لا شيء استُلم بعد
- `partial` — استُلم جزء (الجديد)
- `paid` — مكتمل

---

## القسم الرابع — جدول أثر كل مرحلة

| المرحلة | يضيف schema | يضيف UI | يغيّر سلوك حالي |
|---|---|---|---|
| 1 | ✓ nullable | ✗ | ✗ |
| 2 | ✗ | ✓ صفحة + بطاقة | ✗ |
| 3 | ✓ جدول جديد | اختياري | ✗ |
| 4 | ✓ جدول جديد | ✓ زر | totals تُحدَّث |
| 5 | ✗ | ✓ disabled state | ✓ validation |
| 6 | ✗ (استخدام cols مرحلة 1) | ✓ نموذج + تقرير | ✗ |
| 7 | ✗ | ✗ | ✓ hook جديد |
| 8 | ✓ جدول مستقل | ✓ tab + تقرير | ✗ |
| 9 | ✗ | ✓ تحذير + إشعار | hook إضافي |
| 10 | ✗ | ✓ زر | ✗ |

أكثر مرحلتين "تغيّران" هما **5 (frozen rule)** و **9 (تحذير + إشعار)** — وحتى هذه إضافات تشدّ القواعد، لا تكسر workflow موجود.

---

## القسم الخامس — أسئلة مفتوحة قبل التنفيذ

1. **الترتيب:** كل المراحل بالتسلسل؟ أم subset مثلاً 1+2+5 (الحد الأدنى المحاسبي)؟
2. **العملة:** هل العمل دائماً بـ OMR؟ إن نعم، نحذف حقل العملة بدل توسيعه (الفجوة #19 لا تنفع).
3. **الـ VAT:** هل الشركة مسجّلة VAT (5%)؟ بعض الشركات الصغيرة مُعفاة.
4. **الـ Expenses:** نطاق فعلي للسيستم؟ أو payments side فقط حالياً؟
5. **PDF generation:** عبر مكتبة PHP محلية (Dompdf/Snappy) أو service خارجي؟
6. **Receipt template:** هل الفِرم لها template رسمي للإيصالات نقلده؟
