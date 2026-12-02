import { test, expect, login } from "./fixtures.js";

async function openPatientCreate(page, name, email) {
  await page.goto("/reception/patients");
  await page.getByRole("button", { name: "Tạo bệnh nhân", exact: true }).click();
  const dialog = page.getByRole("dialog");
  await dialog.locator('[name="full_name"]').fill(name);
  await dialog.locator('[name="date_of_birth"]').fill("1992-06-03");
  await dialog.locator('[name="gender"]').selectOption("other");
  await dialog.locator('[name="contact_email"]').fill(email);
  const search = page.waitForResponse((response) =>
    response.url().endsWith("/api/admin/patients/search") && response.request().method() === "POST");
  await dialog.getByRole("button", { name: "Tìm hồ sơ hiện có" }).click();
  const result = await search;
  expect(result.status()).toBe(200);
  const data = await result.json();
  expect(Array.isArray(data.patients)).toBe(true);
  await expect(dialog.getByText("Rà soát hồ sơ có thể trùng")).toBeVisible();
  return { dialog, candidates: data.patients };
}

async function enterWalkIn(page, patient, doctor, doubleSubmit = false) {
  await page.goto("/reception");
  await page.getByPlaceholder("Nhập ít nhất 2 ký tự").fill(patient.name);
  const results = page.getByRole("list", { name: "Kết quả tìm bệnh nhân" });
  await results.getByRole("button", { name: new RegExp(patient.name) }).click();
  await page.getByLabel("Bác sĩ", { exact: true }).selectOption(String(doctor.doctorId));
  const response = page.waitForResponse((response) =>
    response.url().endsWith("/api/admin/operations/walk-ins") && response.request().method() === "POST");
  let submissions = 0;
  const countSubmission = (request) => {
    if (request.url().endsWith("/api/admin/operations/walk-ins") && request.method() === "POST") submissions++;
  };
  page.on("request", countSubmission);
  const submit = page.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" });
  if (doubleSubmit) {
    await submit.evaluate((button) => { button.click(); button.click(); });
  } else {
    await submit.click();
  }
  const result = await response;
  expect(result.status()).toBe(201);
  const body = await result.json();
  await expect(page.getByRole("row").filter({ hasText: patient.name })).toBeVisible();
  page.off("request", countSubmission);
  if (doubleSubmit) expect(submissions).toBe(1);
  return { response: result, entry: body.queue_entry };
}

async function queueAction(page, patient, button) {
  const row = page.getByRole("row").filter({ hasText: patient.name });
  await row.getByRole("button", { name: button, exact: true }).click();
  if (button === "Gọi lượt") {
    await expect(row.getByText("Đã gọi", { exact: true })).toBeVisible();
    return;
  }
  const dialog = page.getByRole("dialog");
  await expect(dialog.getByRole("button", { name: "Xác nhận", exact: true })).toBeDisabled();
  await dialog.getByLabel("Lý do").fill("Synthetic UAT reason");
  await dialog.getByRole("button", { name: "Xác nhận", exact: true }).click();
  await expect(dialog).toBeHidden();
}

test("B-01 patient search and create", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const candidate = fx.patients.search;
  await login(page, receptionist);
  await page.goto("/reception/patients");
  await page.getByPlaceholder("Tên, mã, điện thoại hoặc email").fill(candidate.name);
  await expect(page.getByRole("row").filter({ hasText: candidate.name })).toBeVisible();
  const name = `Synthetic ${fx.marker} new`;
  const email = `${fx.marker}-new@example.invalid`;
  const { dialog, candidates } = await openPatientCreate(page, name, email);
  expect(candidates).toHaveLength(0);
  await expect(dialog.getByText("Không tìm thấy ứng viên theo tiêu chí Backend.")).toBeVisible();
  await dialog.getByText("Tôi đã xem kết quả rà soát", { exact: false }).click();
  await expect(dialog.getByRole("button", { name: "Tạo hồ sơ bệnh nhân", exact: true })).toBeDisabled();
  await dialog.getByText("Tôi đã xác minh danh tính bệnh nhân", { exact: false }).click();
  const response = page.waitForResponse((r) =>
    r.url().endsWith("/api/admin/patients") && r.request().method() === "POST", { timeout: 10_000 });
  await dialog.getByRole("button", { name: "Tạo hồ sơ bệnh nhân", exact: true }).click();
  const created = await response;
  expect(created.status()).toBe(201);
  const body = await created.json();
  expect(body.patient).toMatchObject({
    full_name: name,
    contact_email: email,
    user: { has_account: false },
  });
  expect(Number.isSafeInteger(body.patient.id)).toBe(true);
  expect(body.patient.id).toBeGreaterThan(0);
  expect(body.patient.patient_code).toMatch(/^PT-\d+$/);
  expect(body.patient.id).not.toBe(candidate.id);
  await expect(dialog.getByText("Đã tạo hồ sơ bệnh nhân")).toBeVisible();
  await expect(dialog.getByText("Tạo hồ sơ thành công")).toBeVisible();
});

test("B-02 duplicate review does not merge", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const patient = fx.patients.duplicate;
  await login(page, receptionist);
  const { dialog, candidates } = await openPatientCreate(page, patient.name, `${fx.marker}-other@example.invalid`);
  const match = candidates.find((candidate) => candidate.id === patient.id);
  expect(match).toBeDefined();
  expect(match.full_name).toBe(patient.name);
  expect(match.match_reasons).toContain("name_dob");
  await expect(dialog.getByText(patient.name)).toBeVisible();
  await expect(dialog.locator("article").filter({ hasText: patient.name })
    .getByText("Họ tên và ngày sinh", { exact: false })).toBeVisible();
  await expect(dialog.getByRole("button", { name: "Tạo hồ sơ bệnh nhân", exact: true })).toBeDisabled();
});

for (const [id, offset] of [["B-03 check-in", 5], ["B-04 late recommendation", -25]]) {
  test(id, async ({ page, fx }) => {
    const receptionist = fx.users.receptionist;
    const doctor = fx.doctors.doctor;
    const patient = fx.patients.appointment;
    await login(page, receptionist);
    await page.goto("/reception");
    await page.getByPlaceholder("Nhập từ khóa").fill(patient.name);
    await page.getByRole("list", { name: "Lịch hẹn có thể check-in" }).getByRole("button").click();
    const submit = page.getByRole("button", { name: "Xác nhận đã đến" });
    const first = page.waitForResponse((r) => r.url().endsWith("/api/admin/operations/check-ins")
      && r.request().method() === "POST");
    await submit.click();
    const firstResult = await first;
    if (offset > 0) {
      expect(firstResult.status()).toBe(201);
      const body = await firstResult.json();
      expect(Number(body.queue_entry.doctor_id)).toBe(doctor.doctorId);
      expect(body.queue_entry.room_snapshot).toBeTruthy();
      await expect(page.getByText("Đã xếp lượt", { exact: false })).toBeVisible();
    } else {
      expect(firstResult.status()).toBe(409);
      await page.getByLabel("Phương án").selectOption("reschedule");
      await page.getByLabel("Lý do").fill("Synthetic late arrival");
      const second = page.waitForResponse((r) => r.url().endsWith("/api/admin/operations/check-ins")
        && r.request().method() === "POST");
      await submit.click();
      const result = await second;
      expect(result.status()).toBe(202);
      expect((await result.json()).status).toBe("recommendation_recorded");
      await expect(page.getByText("Đây chưa phải check-in", { exact: false })).toBeVisible();
    }
  });
}

test("B-05 walk-in and idempotent replay", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const doctor = fx.doctors.doctor;
  const patient = fx.patients.walkin;
  await login(page, receptionist);
  const { response, entry } = await enterWalkIn(page, patient, doctor, true);
  const key = response.request().headers()["idempotency-key"];
  expect(key).toBeTruthy();
  const replay = await page.evaluate(async ({ key, patientId, doctorId }) => {
    const response = await fetch("/api/admin/operations/walk-ins", {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "Idempotency-Key": key,
        Authorization: `Bearer ${localStorage.getItem("auth_token")}`,
      },
      body: JSON.stringify({ patient_id: patientId, doctor_id: doctorId }),
    });
    const data = await response.json();
    return { status: response.status, id: data.queue_entry?.id };
  }, { key, patientId: patient.id, doctorId: doctor.doctorId });
  expect(replay.status).toBe(200);
  expect(Number(replay.id)).toBe(Number(entry.id));
});

test("B-06 call skip readmit and withdraw", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const doctor = fx.doctors.doctor;
  const patient = fx.patients.queue;
  await login(page, receptionist);
  const { entry } = await enterWalkIn(page, patient, doctor);
  await queueAction(page, patient, "Gọi lượt");
  await queueAction(page, patient, "Bỏ lượt");
  await expect(page.getByRole("row").filter({ hasText: patient.name }).getByText("Đã bỏ lượt")).toBeVisible();
  const readmission = page.waitForResponse((response) =>
    /\/api\/admin\/operations\/check-ins\/\d+\/readmission$/.test(response.url())
      && response.request().method() === "POST");
  await queueAction(page, patient, "Tiếp nhận lại");
  const readmissionResponse = await readmission;
  expect(readmissionResponse.status()).toBe(201);
  const readmitted = (await readmissionResponse.json()).queue_entry;
  expect(Number(readmitted.id)).not.toBe(Number(entry.id));
  expect(Number(readmitted.check_in_id)).not.toBe(Number(entry.check_in_id));
  expect(Number(readmitted.previous_check_in_id)).toBe(Number(entry.check_in_id));
  expect(Number(readmitted.queue_number)).toBeGreaterThan(Number(entry.queue_number));
  expect(readmitted.status).toBe("waiting");
  const oldRow = page.getByRole("row").filter({
    has: page.getByRole("cell", { name: `#${entry.queue_number}`, exact: true }),
  });
  const waiting = page.getByRole("row").filter({
    has: page.getByRole("cell", { name: `#${readmitted.queue_number}`, exact: true }),
  });
  await expect(oldRow.getByText("Đã bỏ lượt", { exact: true })).toBeVisible();
  await expect(oldRow.getByRole("button", { name: "Tiếp nhận lại" })).toHaveCount(0);
  await expect(waiting.getByText("Đang chờ", { exact: true })).toBeVisible();
  await waiting.getByRole("button", { name: "Rút lượt" }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Lý do").fill("Synthetic withdrawal");
  const withdrawal = page.waitForResponse((response) =>
    response.url().endsWith(`/api/admin/operations/queue-entries/${readmitted.id}/withdraw`)
      && response.request().method() === "PATCH");
  await dialog.getByRole("button", { name: "Xác nhận", exact: true }).click();
  expect((await withdrawal).status()).toBe(200);
  await expect(dialog).toBeHidden();
  await expect(waiting.getByText("Đã rút lượt", { exact: true })).toBeVisible();
  await expect(oldRow.getByText("Đã bỏ lượt", { exact: true })).toBeVisible();
});

test("B-07 stale queue locks writes", async ({ page, fx }) => {
  const receptionist = fx.users.receptionist;
  const doctor = fx.doctors.doctor;
  const patient = fx.patients.stale;
  await login(page, receptionist);
  await enterWalkIn(page, patient, doctor);
  await page.route("**/api/admin/operations/queue?*", (route) => route.abort("failed"));
  const section = page.locator("section").filter({ has: page.getByRole("heading", { name: "Quản lý hàng đợi" }) });
  await section.getByRole("button", { name: "Làm mới" }).click();
  await expect(page.getByText("Không thể xác minh dữ liệu mới")).toBeVisible();
  const row = page.getByRole("row").filter({ hasText: patient.name });
  await expect(row).toBeVisible();
  await expect(row.getByRole("button", { name: "Gọi lượt" })).toBeDisabled();
  await expect(page.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
  await page.unroute("**/api/admin/operations/queue?*");
  await section.getByRole("button", { name: "Làm mới" }).click();
  await expect(row.getByRole("button", { name: "Gọi lượt" })).toBeEnabled();
});
