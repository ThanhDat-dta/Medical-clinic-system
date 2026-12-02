export default class SafeReporter {
  onError(error) {
    const message = error.message ?? "";
    if (message.includes("Browser UAT harness is incomplete")) {
      console.error("Browser UAT harness is incomplete; no browser tests may run.");
    } else {
      console.error("Browser runner error; details withheld to protect synthetic credentials.");
    }
  }

  onTestEnd(test, result) {
    const match = /^(B-0[1-9])(?:\s|$)/.exec(test.title);
    const statuses = ["passed", "failed", "timedOut", "skipped", "interrupted"];
    console.log(JSON.stringify({
      case: match ? match[1] : "UNKNOWN",
      browser_status: statuses.includes(result.status) ? result.status : "unknown",
      database_verification: "not_recorded",
      duration_ms: Number.isSafeInteger(result.duration) && result.duration >= 0 ? result.duration : null,
    }));
  }

  onEnd(result) {
    const statuses = ["passed", "failed", "timedout", "interrupted"];
    console.log(JSON.stringify({ browser_suite_status: statuses.includes(result.status) ? result.status : "unknown" }));
  }
}
