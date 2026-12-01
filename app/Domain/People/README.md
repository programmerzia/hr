# People

Port one-to-one from `resources/js/mock/stores/people.ts` (same validation messages). Invokable classes in `Actions/`.

Actions to port:
- [ ] OnboardEmployee, UpdateEmployee, ChangeStatus, AddSalaryStructure, UpdateBankAccount
- [ ] ToggleChecklistItem, AddDocument, AddAsset, ResetPassword (random temporary password via App\Support\TempPassword, must_change_password=true)
- ChangePassword is done in App\Http\Controllers\Account\PasswordController
