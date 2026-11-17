
// Available GPA grade-point options.
// The 2.25 option is intentionally excluded.
const gradeOptions = [
    4.00,
    3.75,
    3.50,
    3.25,
    3.00,
    2.75,
    2.50,
    2.00,
    1.75,
    1.50,
    1.25,
    1.00,
    0.75,
    0.50,
    0.25,
    0.00
];

// Add a new hypothetical course.
function addCourse() {

    const coursesList =
        document.getElementById("courses-list");

    const newRow = document.createElement("tr");

    const optionsHTML = gradeOptions.map(grade => {
        return `
            <option value="${grade}">
                ${grade.toFixed(2)}
            </option>
        `;
    }).join("");

    newRow.innerHTML = `
        <td>
            <input
                type="text"
                placeholder="Course name"
                aria-label="Course name"
            >
        </td>

        <td>
            <input
                type="number"
                class="course-hours"
                min="1"
                step="1"
                value="3"
                aria-label="Credit hours"
            >
        </td>

        <td>
            <select
                class="course-grade"
                aria-label="Grade points"
            >
                ${optionsHTML}
            </select>
        </td>

        <td>
            <button
                type="button"
                class="remove-course"
                onclick="removeCourse(this)"
            >
                Remove
            </button>
        </td>
    `;

    coursesList.appendChild(newRow);

    resetResult();
}

// Remove a hypothetical course.
function removeCourse(button) {

    const row = button.closest("tr");

    if (row) {
        row.remove();
    }

    resetResult();
}

// Clear the previous calculated result.
function resetResult() {

    const result =
        document.getElementById("gpa-value");

    const error =
        document.getElementById("gpa-error");

    if (result) {
        result.textContent = "--";
    }

    if (error) {
        error.textContent = "";
        error.style.display = "none";
    }
}

// Display validation errors.
function showGPAError(message) {

    resetResult();

    const error =
        document.getElementById("gpa-error");

    if (error) {
        error.textContent = message;
        error.style.display = "block";
    } else {
        alert(message);
    }
}

// Calculate expected cumulative GPA.
function calculateGPA() {

    resetResult();

    // Use exact quality points from the database.
    // Do not multiply by the rounded displayed GPA.
    const qualityPointsInput =
        document.getElementById("current-quality-points");

    const attemptedHoursInput =
        document.getElementById("current-attempted-hours");

    if (!qualityPointsInput || !attemptedHoursInput) {
        showGPAError(
            "Unable to load your current academic record."
        );
        return;
    }

    const currentQualityPoints =
        Number(qualityPointsInput.value);

    const currentAttemptedHours =
        Number(attemptedHoursInput.value);

    if (
        !Number.isFinite(currentQualityPoints) ||
        currentQualityPoints < 0 ||
        !Number.isInteger(currentAttemptedHours) ||
        currentAttemptedHours < 0
    ) {
        showGPAError(
            "Your current academic record is invalid."
        );
        return;
    }

    let totalPoints = currentQualityPoints;
    let totalHours = currentAttemptedHours;

    const rows =
        document.querySelectorAll("#courses-list tr");

    for (const row of rows) {

        const hoursInput =
            row.querySelector(".course-hours");

        const gradeInput =
            row.querySelector(".course-grade");

        if (!hoursInput || !gradeInput) {
            showGPAError(
                "Invalid course information."
            );
            return;
        }

        const hours = Number(hoursInput.value);
        const grade = Number(gradeInput.value);

        if (
            hoursInput.value.trim() === "" ||
            !Number.isInteger(hours) ||
            hours <= 0
        ) {
            showGPAError(
                "Please enter valid credit hours for every course."
            );
            return;
        }

        if (
            !Number.isFinite(grade) ||
            grade < 0 ||
            grade > 4
        ) {
            showGPAError(
                "Please select valid grade points."
            );
            return;
        }

        totalPoints += hours * grade;
        totalHours += hours;
    }

    if (totalHours === 0) {
        showGPAError(
            "Please add at least one course to calculate GPA."
        );
        return;
    }

    const expectedGPA = totalPoints / totalHours;

    document.getElementById("gpa-value").textContent =
        expectedGPA.toFixed(2);
}

// Clear an outdated result when the user edits a course.
document.addEventListener("DOMContentLoaded", function () {

    const coursesList =
        document.getElementById("courses-list");

    if (coursesList) {

        coursesList.addEventListener(
            "input",
            resetResult
        );

        coursesList.addEventListener(
            "change",
            resetResult
        );
    }
});
