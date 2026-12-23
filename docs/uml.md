# UML — منصة دورك (Dourek)

> **For the AI drawing these diagrams:** this file describes the whole Dourek system — a platform for booking appointments at the municipal biometric documents office in Algeria (identity card, passport, driving license). Each section below is one diagram written in Mermaid. Render each one as a separate, clean diagram, keeping every element, relationship and label. Labels in Arabic are the product's own wording; keep them as written (right-to-left text is fine). Do not invent entities, states or steps that are not listed here.

## 0. نظرة عامة على النظام

- **dourek-api:** Laravel 12 (PHP 8.4) REST API، مصادقة Laravel Sanctum (Bearer token)، قاعدة MySQL (TiDB Cloud في الإنتاج).
- **dourek-web:** React 19 + Vite + Tailwind، تطبيق ويب قابل للتثبيت (PWA).
- **الأدوار:** مواطن (citizen)، عون الشباك (agent)، مدير (admin)، والنظام الآلي (المجدول).
- **الفكرة:** المواطن ينشئ حسابًا برقم هاتفه، ويحجز موعدًا **لإيداع ملف** استخراج وثيقة، ويحضر الوثائق المطلوبة يوم الموعد (لا رفع ملفات). العون يمسح رمز QR فيُستقبل الملف. بعد **15 يومًا** من الإيداع تصبح الوثيقة **جاهزة** تلقائيًا ويُشعَر المواطن، فيحجز **موعد استلام**، ويسلّمه العون الوثيقة بمسح QR.

---

## 1. مخططات حالات الاستخدام (Use Case)

> المدير يرث كل صلاحيات العون (مسح QR، تغيير الحالات، ...) إضافة إلى صلاحياته الخاصة.

### 1.1 الزائر والمواطن

```mermaid
flowchart LR
    Visitor(["👤 زائر"])
    Citizen(["👤 المواطن"])

    subgraph Dourek["منصة دورك"]
        UC1("إنشاء حساب: الاسم، اللقب، تاريخ الميلاد، الولاية، البلدية، الهاتف، كلمة المرور")
        UC12("تتبع ملف برقم الوصل + الهاتف")
        UC2("تسجيل الدخول برقم الهاتف")
        UC3("حجز موعد استخراج وثيقة (إيداع الملف)")
        UC4("معرفة الوثائق المطلوبة")
        UC5("حجز موعد استلام وثيقة جاهزة")
        UC6("إلغاء / تأجيل موعد في أي وقت قبل بدايته (الإلغاء المتأخر = إنذار)")
        UC7("تحميل وصل PDF برمز QR")
        UC8("قائمة انتظار فترة ممتلئة")
        UC9("الإشعارات")
        UC10("تعديل الإقامة والهاتف")
        UC11("حذف ملف منتهٍ")
    end

    Visitor --> UC1
    Visitor --> UC12
    Citizen --> UC2 & UC3 & UC5 & UC6 & UC7 & UC8 & UC9 & UC10 & UC11 & UC12
    UC3 -. include .-> UC4
```

### 1.2 عون الشباك والمدير

```mermaid
flowchart LR
    Agent(["👤 عون الشباك"])
    Admin(["👤 المدير"])

    subgraph Dourek["منصة دورك"]
        UA1("تسجيل الدخول بالبريد")
        UA2("مسح QR: استقبال الملف أو تسليم الوثيقة")
        UA3("تغيير حالة الملف: قيد المعالجة / جاهز / مرفوض")
        UA4("إلغاء الغياب")
        UA5("تصحيح تاريخ ميلاد المواطن")
        UA6("مواعيد اليوم والبحث")
        UA7("سجل نشاطي")
        AD1("إدارة الفترات الزمنية والسعة وحصة التلاميذ")
        AD2("إغلاق / فتح يوم")
        AD3("إدارة الأعوان: إنشاء، تجميد، كلمة مرور، حذف")
        AD4("الإحصائيات")
        AD5("سجل النشاط والتنبيهات وتصدير Excel")
        AD6("تنظيف الإشعارات القديمة")
    end

    Agent --> UA1 & UA2 & UA3 & UA4 & UA5 & UA6 & UA7
    Admin --> AD1 & AD2 & AD3 & AD4 & AD5 & AD6
    Admin -. يرث صلاحيات .-> Agent
```

### 1.3 النظام (المجدول)

```mermaid
flowchart LR
    System(["⚙️ النظام (المجدول)"])

    subgraph Dourek["منصة دورك"]
        S1("تعليم الغائبين كل 15 دقيقة")
        S2("تذكير قبل 24 ساعة وقبل ساعتين")
        S3("جعل الوثيقة جاهزة بعد 15 يومًا + إشعار")
    end

    System --> S1 & S2 & S3
```

---

## 2. مخطط الأصناف (Class Diagram) — النطاق

```mermaid
classDiagram
    direction LR

    class User {
        +id: bigint
        +first_name: string
        +last_name: string
        +birth_date: date?
        +birth_locked_at: datetime?
        +wilaya_code: string?
        +commune_id: int?
        +wilaya_name: string?
        +commune_name: string?
        +email: string? «unique, staff»
        +phone: string? «unique, citizen login»
        +password: hashed
        +role: UserRole
        +is_active: bool
        +dossiers() HasMany~Dossier~
        +appointments() HasManyThrough~Appointment~
        +waitlistEntries() HasMany~WaitlistEntry~
        +hasBirthData() bool
        +birthLocked() bool
        +hasResidence() bool
        +bookingBlockedUntil() Carbon?
    }

    class Dossier {
        +id: bigint
        +citizen_id: FK User
        +receipt_number: string «unique, DRK-YYYY-NNNNNN»
        +document_type: DocumentType
        +reason: RequestReason
        +is_student_priority: bool
        +birth_date: date
        +address: string
        +status: DossierStatus
        +rejection_reason: text?
        +citizen() BelongsTo~User~
        +appointment() HasOne~Appointment~ «kind=deposit»
        +pickupAppointment() HasOne~Appointment~ «kind=pickup»
        +logs() HasMany~DossierStatusLog~
        +changeStatus(to, actor, note) void
        +readyAfterDays()$ int
    }

    class Appointment {
        +id: bigint
        +dossier_id: FK Dossier
        +kind: AppointmentKind
        +time_slot_id: FK TimeSlot
        +status: AppointmentStatus
        +qr_token: uuid «unique»
        +checked_in_at: datetime?
        +checked_in_by: FK User?
        +excused_at: datetime?
        +reminded_24h_at: datetime?
        +reminded_2h_at: datetime?
        +isPickup() bool
        +startsAt() Carbon
        +endsAt() Carbon
    }

    class TimeSlot {
        +id: bigint
        +slot_date: date
        +start_time: time
        +end_time: time
        +starts_at: datetime
        +ends_at: datetime
        +capacity: int
        +priority_capacity: int «حصة التلاميذ»
        +PRIORITY_RELEASE_HOURS$ = 48
        +isPriorityReleased() bool
        +remainingFor(booked, studentBooked, student) int
        +occupiedCount() int
        +scopeAvailable()
    }

    class DossierStatusLog {
        +id: bigint
        +dossier_id: FK Dossier
        +from_status: string?
        +to_status: string
        +changed_by: FK User? «null = النظام»
        +note: text?
    }

    class WaitlistEntry {
        +id: bigint
        +user_id: FK User
        +time_slot_id: FK TimeSlot
        +status: waiting | offered
        +offered_at: datetime?
    }

    class BookingWarning {
        +id: bigint
        +user_id: FK User
        +reason: late_cancellation
        +appointment_starts_at: datetime
        +document_type: string?
        +receipt_number: string?
        +created_at: datetime
    }

    class ClosedDay {
        +id: bigint
        +closed_date: date «unique»
        +reason: string?
    }

    class ActivityLog {
        «append-only»
        +id: bigint
        +actor_id: FK User? «null = النظام»
        +actor_role: agent | admin | system
        +action: ActivityAction
        +subject_type: string?
        +subject_id: bigint?
        +old_status: string?
        +new_status: string?
        +note: text?
        +meta: json «phone_last4, ...»
        +ip_address: string?
        +created_at: datetime
    }

    class DatabaseNotification {
        +id: uuid
        +notifiable_id: FK User
        +type: string
        +data: json
        +read_at: datetime?
    }

    User "1" --> "0..*" Dossier : citizen_id
    Dossier "1" --> "0..1" Appointment : موعد إيداع (deposit)
    Dossier "1" --> "0..1" Appointment : موعد استلام (pickup)
    TimeSlot "1" --> "0..*" Appointment
    User "0..1" --> "0..*" Appointment : checked_in_by (عون)
    Dossier "1" --> "0..*" DossierStatusLog
    User "0..1" --> "0..*" DossierStatusLog : changed_by
    User "1" --> "0..*" BookingWarning : إنذارات (إلغاء متأخر)
    User "1" --> "0..*" WaitlistEntry
    TimeSlot "1" --> "0..*" WaitlistEntry
    User "0..1" --> "0..*" ActivityLog : actor
    User "1" --> "0..*" DatabaseNotification

    class UserRole {
        <<enumeration>>
        citizen
        agent
        admin
    }
    class DocumentType {
        <<enumeration>>
        identity_card
        passport
        driving_license
    }
    class RequestReason {
        <<enumeration>>
        first_time
        renewal
        loss
    }
    class DossierStatus {
        <<enumeration>>
        waiting
        received
        processing
        ready
        delivered
        rejected
        absent
        cancelled «قديم: لم يعد يُستعمل، الإلغاء يحذف الملف»
        +isActive() bool
        +allowedNext() array
    }
    class AppointmentKind {
        <<enumeration>>
        deposit
        pickup
    }
    class AppointmentStatus {
        <<enumeration>>
        booked
        attended
        cancelled
        missed
    }
    class DocumentKind {
        <<enumeration>>
        birth_certificate
        residence_certificate
        old_document
        loss_declaration
        medical_certificate
        identity_card_copy
        school_certificate
    }
    class ActivityAction {
        <<enumeration>>
        processing_started
        dossier_ready
        dossier_rejected
        checked_in
        document_delivered
        absence_reverted
        birth_date_corrected
        agent_created / suspended / reactivated / password_reset / deleted
        day_closed / day_reopened
        slots_generated / slot_updated / slot_deleted
        documents_purged
        log_exported
        marked_absent
        reminder_sent
    }

    User ..> UserRole
    Dossier ..> DocumentType
    Dossier ..> RequestReason
    Dossier ..> DossierStatus
    Appointment ..> AppointmentKind
    Appointment ..> AppointmentStatus
    ActivityLog ..> ActivityAction
```

---

## 3. مخطط الأصناف — طبقة الخدمات والتحكم

```mermaid
classDiagram
    direction LR

    class AuthController {
        +register(RegisterRequest)
        +login(LoginRequest)
        +logout()
        +me()
    }
    class TrackController { +__invoke(receipt_number, phone) }
    class RequirementController { +__invoke(document_type, reason, is_student) }
    class PublicStatsController { +__invoke() }

    class CitizenDossierController {
        +index()
        +store(StoreDossierRequest)
        +show(dossier)
        +bookPickup(dossier, time_slot_id)
        +destroy(dossier)
    }
    class CitizenAppointmentController {
        +cancel(appointment)
        +reschedule(appointment, time_slot_id)
        +cancelSigned(appointment) «رابط موقّع من التذكير»
    }
    class CitizenProfileController { +update(birth_date, wilaya_code, commune_id, phone) }
    class CitizenSlotController { +index(student) }
    class CitizenWaitlistController { +index() +store() +destroy() }
    class NotificationController { +index() +read() +readAll() +destroy() +destroyRead() }
    class ReceiptController { +__invoke(appointment) PDF }

    class AgentAppointmentController {
        +index(date, search, kind) «مُرقَّم»
        +checkIn(qr_token)
        +revertAbsence(appointment, mode, reason)
    }
    class AgentDossierController {
        +show(dossier)
        +updateStatus(status, rejection_reason)
        +updateCitizenBirth(birth_date)
    }
    class MyActivityController { +__invoke() }

    class AdminSlotController { +index() +store() +update() +destroy() }
    class AdminClosedDayController { +index() +store() +destroy() }
    class AdminAgentController { +index() +store() +update() +resetPassword() +destroy() }
    class AdminStatsController { +__invoke() }
    class AdminActivityController { +summary() +logs() +export() «xlsx» }
    class AdminCleanupController { +preview() +purge() }

    class BookingService {
        +book(citizen, data) Appointment
        +bookPickup(dossier, slotId, citizen) Appointment
        +cancel(appointment, citizen) Appointment «الإيداع: يحذف الملف»
        +discardCancelledDeposit(appointment) bool
        +reschedule(appointment, newSlotId, citizen) Appointment
        +afterCancellation(appointment, actor, note)
    }
    class DayClosureService { +close(date, reason, cancelAppointments, admin) }
    class DocumentRequirements {
        +for(type, reason, student)$ DocumentKind[]
        +studentEligible(type, reason)$ bool
    }
    class DossierPurger { +canPurge(dossier) +purge(dossier) }
    class AppointmentReceiptService { +render(appointment) PDF «mPDF» }
    class ActivityLogger { +log(action, subject, details) +asSystem(callback) +withContext() }
    class ActivityReport { +summary(period) +logs(period, filters) +alerts() +present(log) }
    class ActivityExport { +summary() +logs() «Xlsx» }
    class Phone { +normalize(value)$ «05xxxxxxxx» }
    class Algeria { +wilaya(code)$ +commune(id)$ +communeBelongsTo(id, code)$ }

    class MarkAbsentAppointments { «appointments:mark-absent, كل 15 دقيقة» }
    class SendReminders { «appointments:send-reminders، كل 5 دقائق» }
    class MarkDossiersReady { «dossiers:auto-ready، كل ساعة» }

    class EnsureRole { «middleware role:citizen|agent|admin» }

    CitizenDossierController --> BookingService
    CitizenAppointmentController --> BookingService
    CitizenDossierController --> DossierPurger
    AdminClosedDayController --> DayClosureService
    DayClosureService --> BookingService
    BookingService --> DocumentRequirements
    RequirementController --> DocumentRequirements
    ReceiptController --> AppointmentReceiptService
    AdminActivityController --> ActivityReport
    AdminActivityController --> ActivityExport
    ActivityExport --> ActivityReport
    AuthController --> Phone
    AuthController --> CitizenProfileController : residenceAttributes()
    CitizenProfileController --> Algeria
    TrackController --> Phone
    MarkAbsentAppointments --> ActivityLogger
    MarkDossiersReady --> ActivityLogger
```

### الإشعارات والأحداث والمراقِبات

```mermaid
classDiagram
    class DossierStatusChanged { «جاهز → احجز الاستلام / مرفوض + السبب» }
    class AppointmentReminder { «قبل 24 ساعة وقبل ساعتين + رابط إلغاء موقّع» }
    class AppointmentMissed
    class AppointmentCancelledByClosure
    class SlotAvailable { «لقائمة الانتظار» }

    class AppointmentCancelled { <<event>> }
    class StaffActionPerformed { <<event>> }
    class NotifyWaitlistOnCancellation { <<listener>> «يُشعر أول 3 منتظرين» }

    class DossierActivityObserver { <<observer>> }
    class AppointmentActivityObserver { <<observer>> }
    class ClosedDayActivityObserver { <<observer>> }
    class AgentAccountObserver { <<observer>> }

    AppointmentCancelled --> NotifyWaitlistOnCancellation
    NotifyWaitlistOnCancellation --> SlotAvailable
    DossierActivityObserver --> ActivityLog : يكتب
    AppointmentActivityObserver --> ActivityLog : يكتب
    ClosedDayActivityObserver --> ActivityLog : يكتب
    AgentAccountObserver --> ActivityLog : يكتب
```

---

## 4. مخطط قاعدة البيانات (ER)

```mermaid
erDiagram
    users ||--o{ dossiers : "citizen_id"
    dossiers ||--o| appointments : "deposit (dossier_id, kind)"
    dossiers ||--o| appointments : "pickup (dossier_id, kind)"
    time_slots ||--o{ appointments : "time_slot_id"
    users |o--o{ appointments : "checked_in_by"
    dossiers ||--o{ dossier_status_logs : "dossier_id"
    users |o--o{ dossier_status_logs : "changed_by"
    users ||--o{ booking_warnings : "user_id"
    users ||--o{ waitlist_entries : "user_id"
    time_slots ||--o{ waitlist_entries : "time_slot_id"
    users |o--o{ activity_logs : "actor_id"
    users ||--o{ notifications : "notifiable_id"
    users ||--o{ personal_access_tokens : "tokenable_id"

    users {
        bigint id PK
        varchar first_name
        varchar last_name
        date birth_date "nullable"
        timestamp birth_locked_at "nullable"
        varchar wilaya_code "nullable"
        int commune_id "nullable"
        varchar wilaya_name "nullable"
        varchar commune_name "nullable"
        varchar email UK "nullable"
        varchar phone UK "nullable"
        varchar password
        varchar role "INDEX"
        tinyint is_active
    }
    time_slots {
        bigint id PK
        date slot_date "UK(slot_date,start_time)"
        time start_time
        time end_time
        datetime starts_at "INDEX"
        datetime ends_at "INDEX"
        smallint capacity
        smallint priority_capacity
    }
    dossiers {
        bigint id PK
        bigint citizen_id FK "INDEX(citizen_id,document_type,status)"
        varchar receipt_number UK
        varchar document_type
        varchar reason
        tinyint is_student_priority
        date birth_date
        varchar address
        varchar status "INDEX(status,updated_at)"
        text rejection_reason "nullable"
    }
    appointments {
        bigint id PK
        bigint dossier_id FK "UK(dossier_id,kind)"
        varchar kind "deposit|pickup"
        bigint time_slot_id FK "INDEX(time_slot_id,status)"
        varchar status "INDEX(status,time_slot_id)"
        char qr_token UK
        timestamp checked_in_at "nullable"
        bigint checked_in_by FK "nullable"
        timestamp excused_at "nullable"
        timestamp reminded_24h_at "nullable"
        timestamp reminded_2h_at "nullable"
    }
    dossier_status_logs {
        bigint id PK
        bigint dossier_id FK
        varchar from_status "nullable"
        varchar to_status
        bigint changed_by FK "nullable"
        text note "nullable"
    }
    booking_warnings {
        bigint id PK
        bigint user_id FK "INDEX(user_id,created_at)"
        varchar reason "late_cancellation"
        datetime appointment_starts_at
        varchar document_type "nullable"
        varchar receipt_number "nullable"
        timestamp created_at
    }
    closed_days {
        bigint id PK
        date closed_date UK
        varchar reason "nullable"
    }
    waitlist_entries {
        bigint id PK
        bigint user_id FK "UK(user_id,time_slot_id)"
        bigint time_slot_id FK "INDEX(time_slot_id,status)"
        varchar status "waiting|offered"
        timestamp offered_at "nullable"
    }
    activity_logs {
        bigint id PK
        bigint actor_id FK "INDEX(actor_id,created_at)"
        varchar actor_role
        varchar action "INDEX(action,created_at)"
        varchar subject_type "INDEX(subject_type,subject_id)"
        bigint subject_id
        varchar old_status
        varchar new_status
        text note
        json meta
        varchar ip_address
        timestamp created_at "INDEX"
    }
    notifications {
        char id PK
        varchar type
        varchar notifiable_type
        bigint notifiable_id
        text data
        timestamp read_at "nullable"
    }
    personal_access_tokens {
        bigint id PK
        varchar tokenable_type
        bigint tokenable_id
        varchar token UK
    }
```

---

## 5. مخطط حالات الملف (Dossier State Machine)

```mermaid
stateDiagram-v2
    [*] --> waiting : المواطن يحجز موعد إيداع
    waiting --> received : العون يمسح QR الإيداع
    waiting --> absent : فات الموعد دون حضور (النظام)
    waiting --> [*] : إلغاء موعد الإيداع من المواطن أو بإغلاق اليوم (يُحذف الملف نهائيًا)
    absent --> received : العون يلغي الغياب
    received --> processing : العون
    received --> rejected : العون (السبب إجباري)
    processing --> rejected : العون (السبب إجباري)
    received --> ready : العون، أو النظام بعد 15 يومًا من الإيداع
    processing --> ready : العون، أو النظام بعد 15 يومًا من الإيداع
    ready --> delivered : العون يمسح QR الاستلام
    delivered --> [*]
    rejected --> [*]
    absent --> [*] : حذف الملف تلقائيًا بعد انتهاء اليوم (الإنذار يبقى)

    note right of ready
        إشعار للمواطن: «وثيقتك جاهزة، احجز موعد الاستلام»
        فوات موعد الاستلام أو إلغاؤه لا يغيّر الحالة
    end note
    note right of waiting
        الحالات النشطة (waiting, received, processing)
        تمنع حجزًا ثانيًا لنفس نوع الوثيقة (RG02)
    end note
```

## 6. مخطط حالات الموعد (Appointment)

```mermaid
stateDiagram-v2
    [*] --> booked : حجز (إيداع أو استلام)
    booked --> booked : تأجيل إلى فترة أخرى (أي وقت قبل البداية)
    booked --> attended : مسح QR عند الشباك
    booked --> cancelled : إلغاء المواطن (أي وقت قبل البداية) / إغلاق اليوم
    booked --> missed : انتهت الفترة + 10 دقائق سماح
    missed --> attended : العون يلغي الغياب
    missed --> booked : إعادة حجز موعد استلام (نفس السطر، QR جديد)
    cancelled --> booked : إعادة حجز موعد استلام (نفس السطر، QR جديد)
    attended --> [*]

    note right of missed
        3 إنذارات خلال 6 أشهر (غياب إيداع غير معذور
        أو إلغاء إيداع قبل أقل من 24 ساعة)
        = منع الحجز 14 يومًا (الاستلام لا يُحتسب)
    end note
```

## 7. مخطط حالات قائمة الانتظار

```mermaid
stateDiagram-v2
    [*] --> waiting : المواطن ينضم لفترة ممتلئة
    waiting --> offered : أُلغي موعد في الفترة (أول 3 منتظرين) + إشعار SlotAvailable
    waiting --> [*] : المواطن يغادر القائمة
    offered --> [*] : يحجز المكان أو يتركه (أسبقية الحجز)
```

---

## 8. مخططات التسلسل (Sequence)

### 8.1 إنشاء الحساب وتسجيل الدخول

```mermaid
sequenceDiagram
    actor C as المواطن
    participant W as dourek-web (Register)
    participant A as API /register
    participant P as Phone / Algeria
    participant DB as MySQL

    C->>W: الاسم، اللقب، تاريخ الميلاد، الولاية، البلدية، الهاتف، كلمة المرور
    W->>W: تحقق محلي + نافذة تأكيد (تاريخ الميلاد يُقفل بعد أول حجز)
    C->>W: تأكيد
    W->>A: POST /api/register
    A->>P: normalize(phone) ثم communeBelongsTo(commune, wilaya)
    alt بيانات غير صالحة أو هاتف مكرر
        A-->>W: 422 + أخطاء الحقول
    else صالحة
        A->>DB: INSERT users (role = citizen)
        A-->>W: 201 {token, user}
        W-->>C: تحويل إلى «فضائي»
    end

    Note over C,A: لاحقًا: POST /api/login {login: هاتف أو بريد, password}<br/>«@» = بريد (عون/مدير)، غير ذلك = هاتف مواطن
```

### 8.2 حجز موعد استخراج وثيقة (إيداع)

```mermaid
sequenceDiagram
    actor C as المواطن
    participant W as dourek-web (Book)
    participant A as API
    participant B as BookingService
    participant DB as MySQL

    C->>W: نوع الحجز = «استخراج وثيقة»
    C->>W: نوع الوثيقة + السبب (+ تلميذ BEM؟)
    W->>A: GET /api/requirements
    A-->>W: قائمة الوثائق التي يُحضرها
    W->>A: GET /api/citizen/slots?student=0|1
    A-->>W: الفترات المتاحة (السعة - المحجوز - حصة التلاميذ غير المُفرَج عنها)
    C->>W: اختيار الفترة ثم تأكيد
    W->>A: POST /api/citizen/dossiers
    A->>B: book(citizen, data)
    B->>DB: BEGIN + lockForUpdate(time_slot)
    B->>B: تحقق: بيانات الميلاد والإقامة، يوم غير مغلق، لا ملف نشط لنفس الوثيقة (RG02)، لا حظر غياب، سعة متاحة
    B->>DB: INSERT dossier (waiting, receipt_number) + appointment (deposit, booked, qr_token)
    B->>DB: قفل تاريخ الميلاد على الحساب (birth_locked_at) + COMMIT
    B-->>A: Appointment
    A-->>W: 201 + الوصل
    W-->>C: وصل برمز QR + الوثائق المطلوبة + تحميل PDF
```

### 8.3 يوم الإيداع عند الشباك

```mermaid
sequenceDiagram
    actor G as العون
    participant W as dourek-web (Agent)
    participant A as API /agent/check-in
    participant DB as MySQL
    participant L as ActivityLogger

    G->>W: مسح QR المواطن (كاميرا)
    W->>A: POST /api/agent/check-in {qr_token}
    A->>DB: lockForUpdate(appointment)
    alt موعد إيداع اليوم وحالته booked
        A->>DB: appointment = attended, checked_in_at = now, checked_in_by = العون
        A->>DB: dossier: waiting → received + سجل الحالة
        A->>L: checked_in
        A-->>W: الملف + قائمة الوثائق للتحقق منها يدويًا
    else رمز غير صالح / ليس اليوم / مستعمل
        A-->>W: 422 + السبب
    end
    G->>W: (اختياري) قيد المعالجة / مرفوض + السبب
    W->>A: PATCH /api/agent/dossiers/{id}/status
```

### 8.4 الجهوزية التلقائية بعد 15 يومًا ثم الاستلام

```mermaid
sequenceDiagram
    participant S as المجدول (schedule:work)
    participant R as dossiers:auto-ready
    participant DB as MySQL
    participant N as DossierStatusChanged
    actor C as المواطن
    participant A as API
    actor G as العون

    S->>R: كل ساعة
    R->>DB: ملفات received/processing وموعد إيداعها attended و checked_in_at ≤ الآن - 15 يومًا
    loop لكل ملف (chunkById 100)
        R->>DB: BEGIN + lockForUpdate + إعادة فحص الحالة
        R->>DB: status = ready + سجل «جاهزة تلقائيًا» (changed_by = null)
        R->>DB: activity_logs (actor_role = system, dossier_ready)
        R->>N: notify(citizen)
        N-->>C: «وثيقتك جاهزة للاستلام، احجز موعدًا»
    end

    C->>A: حجز موعد ← «استلام وثيقة جاهزة» ← اختيار الوثيقة والفترة
    A->>DB: BookingService.bookPickup: appointment (pickup, booked, qr جديد)
    A-->>C: وصل الاستلام برمز QR

    G->>A: POST /api/agent/check-in {qr_token الاستلام}
    A->>DB: appointment = attended، dossier: ready → delivered
    A->>DB: activity_logs (document_delivered)
```

### 8.5 الإلغاء وقائمة الانتظار

```mermaid
sequenceDiagram
    actor C as المواطن
    participant A as API
    participant B as BookingService
    participant E as AppointmentCancelled (event)
    participant L as NotifyWaitlistOnCancellation
    actor O as منتظرون (أول 3)

    C->>A: POST /api/citizen/appointments/{id}/cancel
    A->>B: cancel() — مسموح في أي وقت قبل الموعد؛ قبل أقل من 24 ساعة: BookingWarning + إشعار LateCancellationWarning
    B->>B: appointment = cancelled
    alt موعد إيداع
        B->>B: DossierPurger: حذف الملف نهائيًا (المواعيد، السجل، الإشعارات)
    else موعد استلام
        B->>B: dossier يبقى ready
    end
    B->>E: dispatch
    E->>L: handle
    L->>O: waitlist: waiting → offered + إشعار SlotAvailable
```

### 8.6 تعليم الغائبين والتذكيرات (آلي)

```mermaid
sequenceDiagram
    participant S as المجدول
    participant M as appointments:mark-absent
    participant R as appointments:send-reminders
    participant DB as MySQL
    actor C as المواطن

    S->>M: كل 15 دقيقة
    M->>DB: مواعيد booked انتهت فترتها + 10 دقائق
    M->>DB: appointment = missed
    alt إيداع
        M->>DB: dossier = absent
    else استلام
        M->>DB: dossier يبقى ready (سجل «لم يحضر»)
    end
    M-->>C: إشعار AppointmentMissed

    S->>R: كل 5 دقائق
    R->>DB: مواعيد booked بعد ~24 ساعة أو ~ساعتين ولم يُذكَّر بها
    R-->>C: إشعار AppointmentReminder (+ رابط إلغاء موقّع)
    R->>DB: reminded_24h_at / reminded_2h_at
```

### 8.7 إغلاق يوم من طرف المدير

```mermaid
sequenceDiagram
    actor M as المدير
    participant A as API /admin/closed-days
    participant D as DayClosureService
    participant B as BookingService
    actor C as المواطنون المعنيون

    M->>A: POST {date, reason, cancel_appointments}
    A->>D: close()
    D->>D: INSERT closed_days
    opt cancel_appointments = true
        loop كل موعد booked في ذلك اليوم
            D->>B: afterCancellation()
            Note right of B: الإيداع → يُحذف الملف نهائيًا<br/>الاستلام → الملف يبقى جاهزًا
            D-->>C: إشعار AppointmentCancelledByClosure
        end
    end
    D->>D: سجل النشاط day_closed
```

---

## 9. مخطط المكونات والنشر (Component / Deployment)

```mermaid
flowchart TB
    subgraph Client["المتصفح / تطبيق PWA مثبّت"]
        subgraph Web["dourek-web — React 19 + Vite + Tailwind"]
            Pages["الصفحات: Home, Login, Register, Track,<br/>citizen/Dashboard, citizen/Book,<br/>agent/Dashboard, agent/DossierDialog, agent/MyActivity,<br/>admin/Dashboard (Slots, ClosedDays, Agents, Stats), admin/Activity"]
            Comp["مكوّنات: QrScanner, SlotPicker, StatusTimeline, StatusBadge,<br/>RequiredDocuments, ResidenceFields, BirthData, NotificationBell, ..."]
            Ctx["AuthContext + ProtectedRoute (حسب الدور)"]
            Http["services/api.js — axios + Bearer token"]
            Pages --> Comp
            Pages --> Ctx
            Pages --> Http
        end
    end

    subgraph Server["حاوية Docker (Render) — php:8.4-apache"]
        subgraph Sup["Supervisor"]
            Apache["Apache → Laravel (public/index.php)"]
            Sched["php artisan schedule:work<br/>mark-absent 15د · send-reminders 5د · auto-ready ساعة"]
            Queue["php artisan queue:work"]
        end
        subgraph Laravel["dourek-api — Laravel 12"]
            Routes["routes/api.php<br/>auth:sanctum + role:citizen|agent|admin + throttle"]
            Ctrls["Controllers (Citizen / Agent / Admin / Public)"]
            Svcs["Services: BookingService, DayClosureService,<br/>DocumentRequirements, DossierPurger,<br/>AppointmentReceiptService (mPDF), ActivityLogger/Report/Export (xlsx)"]
            Models["Eloquent Models + Observers + Notifications (database)"]
            Routes --> Ctrls --> Svcs --> Models
        end
        Apache --> Routes
        Sched --> Models
        Queue --> Models
    end

    DB[("TiDB Cloud (MySQL)<br/>TLS")]

    Http -- "HTTPS JSON /api/*" --> Apache
    Models -- "PDO + TLS" --> DB
```

---

## 10. قواعد العمل (للرجوع إليها أثناء الرسم)

| الرمز | القاعدة |
|---|---|
| RG01 | الحساب يُنشأ برقم هاتف فريد (يُوحَّد إلى 05/06/07xxxxxxxx) |
| RG02 | لا ملفين نشطين لنفس نوع الوثيقة للمواطن نفسه |
| RG03 | لا حجز في فترة امتلأت سعتها (قفل FOR UPDATE على الفترة) |
| RG04 | الحجز من الغد فصاعدًا، لا في اليوم نفسه، ولا في يوم مغلق |
| RG07 | الإلغاء والتأجيل مسموحان في أي وقت قبل بداية الموعد؛ إلغاء موعد إيداع قبل أقل من 24 ساعة يُسجَّل إنذارًا (التأجيل بلا إنذار) |
| — | إلغاء موعد الإيداع (من المواطن أو بإغلاق المدير لليوم) يحذف الملف نهائيًا؛ إلغاء موعد الاستلام يُبقي الوثيقة جاهزة |
| — | مسح QR يقبل مواعيد اليوم فقط |
| — | الغياب يُسجَّل بعد نهاية الفترة + 10 دقائق |
| — | 3 إنذارات في 6 أشهر (غياب إيداع غير معذور أو إلغاء متأخر) ⇒ منع الحجز 14 يومًا |
| — | حصة التلاميذ (بطاقة تعريف، أول مرة، مقبل على BEM) تُحجز لهم حتى 48 ساعة قبل الفترة ثم تُفرَج للجميع |
| — | الوثيقة تصبح جاهزة تلقائيًا بعد 15 يومًا من الإيداع (`DOCUMENT_READY_AFTER_DAYS`) |
| — | موعد الاستلام يشارك سعة الفترة ولا يُحتسب في حصة التلاميذ، ولا عقوبة على فواته |
| — | تاريخ الميلاد يُقفل بعد أول حجز، ويصحّحه العون فقط |
| — | سجل النشاط للإضافة فقط (append-only) ويُسجَّل فيه آخر 4 أرقام من الهاتف |
