# WorkPulse deployment from GitHub

Please connect the WorkPulse face service once to the same private GitHub API repository, branch main. No ZIP upload is needed.

1. Keep the existing PHP deployment and https://lovyamdelights.com/api. Add a separate Hostinger Node.js Web App via GitHub. Select main, Root directory face-node, Express, Node 22, npm with optional dependencies, npm run build, server.js, npm start. Enable automatic deployments on main. Use https://face.lovyamdelights.com with SSL and the platform PORT. No WEIGHTS_DIR override. Both required models are included.
2. Generate two different keys with openssl rand -hex 32 twice. Set FACE_API_KEY and FACE_TEMPLATE_KEY privately in the Node app. Back them up securely. Keep FACE_TEMPLATE_KEY stable and only on Node. Never put keys in Git or chat.
3. After Node starts, deploy the PHP changes from the same revision via the existing process. On the PHP site set APP_ENV=production and these private settings or use workpulse-face.json ABOVE public_html as documented in face-node/HOSTINGER.md.
WORKPULSE_FACE_ENGINE=node-v1
COMPREFACE_URL=https://face.lovyamdelights.com
COMPREFACE_API_KEY=the same value as FACE_API_KEY
4. Back up first and verify staging before switching production. Run php scripts/face_readiness.php from the PHP root and confirm READY. Test employee enrollment with consent, wrong-face rejection and correct Punch In and Out. Arrange HR re-enrollment for old Python references. Keep service directories, credentials, debug files and models out of the PHP web root.
5. Please confirm both deployment paths and the tested commit. PHP still follows your usual deployment process. If automatic PHP deployment is required, enable it only for the existing reviewed PHP release process. Do not replace the PHP website with Node.

## PHP private file option

Use this file only when the PHP project root is named public_html. Environment variables take priority. For a different layout set the variables instead. Restrict file access to the PHP account.

```json
{
  "WORKPULSE_FACE_ENGINE": "node-v1",
  "COMPREFACE_URL": "https://face.lovyamdelights.com",
  "COMPREFACE_API_KEY": "REPLACE_WITH_FACE_API_KEY"
}
```

## Release checks

- Confirm model licensing, private repository access, employee consent and sufficient Node resources. Do not publish the source as a static site. Exclude face-service, face-node, .git, .env, users_debug.json, test code and archives from PHP releases. Check for tracked secrets and rotate exposed values. Preserve production DB, JWT settings and uploads. Ensure login does not write public debug data.
- Deploy api/attendance/face.php and face-enroll.php, includes/AttendanceFace.php, config/compreface_service.php and scripts/face_readiness.php. Both punch handlers must use verifyAttendanceFace and read face_data. Check users.face_data has LONGTEXT capacity. PHP needs cURL with HTTPS, mbstring and sufficient photo upload limits. Keep FACE_VERIFICATION_LOCKED false for the rollout and the minimum threshold at 0.65 or higher.
- The build probes both models. Startup checks the keys. An anonymous GET /health/ready should return 403. Verify PHP readiness separately. Test concurrency before shift start because each Node process handles one inference at a time. The service compares identity and does not prove liveness.
- Future pushes to main trigger Node deployment when enabled. Verify the deployed revision in hPanel. Keep PHP and Node contracts compatible across independent rollouts. Do not enable Node in PHP before Node is healthy. For rollback revert both deployments and private settings together. Coordinate restoration of matching reference fields with HR, keeping later attendance intact. Do not bulk-reset users.

Hostinger instructions: https://www.hostinger.com/support/how-to-deploy-monorepos-with-npm-yarn-or-pnpm-on-hostinger/
