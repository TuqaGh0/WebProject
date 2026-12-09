
## Admin foundation setup

1. In phpMyAdmin, export the existing smart_university database. Compare the live users definition with database/admin-foundation.sql before importing the migration into a disposable copy. The migration is intended to run once and is required before deploying the updated login and guards.
2. With MariaDB running and the project configured to use the migrated database, run the CLI provisioner from the project root in PowerShell:

   ```powershell
   & ../../php/php.exe scripts/create-admin.php
   ```

   Enter the administrator's name, unique email, and unique University ID. Save the generated password securely. The database stores its hash.
3. In XAMPP, start Apache and open the existing login page. Choose Administrator and use the provisioned credentials. Verify the dashboard counts against the database. Sign out and open admin-dashboard.php directly to verify it redirects to login.
4. Repeat the direct URL check while signed in as a Student and as a Doctor. Verify each role still lands on its own dashboard and that public registration rejects the admin role.

## Admin academic management setup

After applying the foundation migration, import database/admin-academics.sql once in phpMyAdmin. Existing majors retain their faculty and can be assigned to a department from the Admin portal.

Sign in as an administrator and open the management cards. In a disposable database, create or edit a department, major, course, study plan entry, student, and doctor. Verify that duplicate IDs and course codes are rejected and that the student's existing portal reflects the assigned major and plan. Open Audit Log and verify the before and after values, then reset a test account password and verify that the generated password is absent from the log.

## Daleel Academic Advisor

Students can open Academic Advisor from their dashboard. The PHP endpoint forwards the question, language, and conversation reference to Daleel on 127.0.0.1:8000. The portal does not attach account details or academic records.

Install the pinned Python dependencies and build the Daleel index using the [Daleel repository instructions](https://github.com/batool889/unscripted-). The portal has its own interface, so building the React frontend is optional. From the Daleel checkout, set GEMINI_API_KEY in its local .env file and start the backend:

```powershell
& ./.venv/Scripts/python.exe -m uvicorn app.main:app --host 127.0.0.1 --port 8000
```

Open http://127.0.0.1:8000/api/health to verify the index and Gemini configuration. Keep Daleel bound to localhost and its checkout outside the Apache document root.

The local Daleel installation also supports GROQ_API_KEY and GROQ_MODEL in its .env file. When the Groq key is present, Daleel uses Groq for both answer generation and claim verification. Restart the backend after editing .env. The health endpoint reports the active model in generation_model.

## Admin registration management

See [Registration Management](REGISTRATION-MANAGEMENT.md) for the migration, setup, verification results, and screenshots.
