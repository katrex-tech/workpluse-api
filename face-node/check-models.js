'use strict';
// Exercise the same runtime and model checks as production without keys or employee data.
const {load} = require('./recognition');
load().then(() => console.log('Both WorkPulse face models loaded.')).catch(error => {
  console.error('Face model check failed:', error.message);
  process.exitCode = 1;
});
