# add-role

Add a new role (or change a role's powers) end-to-end. Roles are strings checked at runtime — there is no migration, which makes it easy to miss a site. Work through ALL of these.

## Current roles (User::ROLES)
`admin · engineer · accountant · freelancer · freelancer_lead · pm · business developer`

## Integration sites — every one of them

### 1. `app/Models/User.php`
- Add to the `ROLES` constant (the employees page builds its role picker from it).
- Decide which **gate methods** include it: `canManageProjects`, `canEditTaskBudget`, `canViewPayments`, `canManagePayments` (⚠️ firm policy: accountant ONLY), `canViewExpenses`, `canManageExpenses`, `canViewFreelancerQueues`. Add a new `canX()` only for a genuinely new permission domain.

### 2. Controllers — inline `hasRole(...)` calls
```bash
grep -rn "hasRole(" app/Http/Controllers/ app/Models/ | grep -v "function hasRole"
```
Review each hit. Special attention:
- `WorkflowTaskController::assertAssigneeRoleFits` — who may OWN a task: `['engineer','freelancer','pm','admin']` (+ accountant for finance/accounting TSRs). Add the new role here if it executes work, or task assignment to it will 422.
- `WorkflowTaskController::update` permission matrix (manager / assignee / accountant carve-out).
- Notification audience queries (`where('role', ...)->orWhereHas('secondaryRoles', ...)`) in WorkflowTask helpers and console commands — should the new role receive admin/PM-style pings?

### 3. Views
```bash
grep -rn "hasRole\|canManage\|canView" resources/views/ | grep -v node_modules
```
- `components/layout.blade.php` — sidebar + mobile drawer links (which pages does the role see?).
- `sheet.blade.php` — own queue vs team view vs freelancer-lead read-only oversight.
- `employees.blade.php` — role picker renders from User::ROLES; verify labels.

### 4. Secondary roles
`user_roles` lets one person hold extra roles; `hasRole` checks the union, `isAdmin()` checks PRIMARY only. `syncRoleList(['a','b'])` = first primary, rest secondary, transactional. No change needed for a new role — but test a user holding it as a secondary.

### 5. Seeders + memory
- `UserSeeder` — add a sample user if useful for local dev.
- Update `CLAUDE.md`'s Roles section AND the permission-policy memory if the matrix changed.

### 6. Tests
```php
it('lets a <role> do X but not Y', function () {
    $u = App\Models\User::create(['name'=>'R','email'=>'r'.uniqid().'@x.test','password'=>'x','role'=>'newrole']);
    $this->actingAs($u)->postJson('/guarded-endpoint', [...])->assertStatus(403);
});
```
Cover: a positive (what they CAN do), a negative (403 on what they can't), and the secondary-role variant.

## Verify nothing was missed
```bash
grep -rn "'engineer'\|\"engineer\"" app/ resources/views/ --include='*.php' | grep -v test
```
Run the same grep for the closest existing role to your new one — every hardcoded role list it appears in is a site you must decide on. Finish with the `role-guard` agent for a full audit.
