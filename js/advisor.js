const advisorForm = document.getElementById("advisor-form");
const advisorMessages = document.getElementById("advisor-messages");
const advisorStatus = document.getElementById("advisor-status");
const advisorQuestion = document.getElementById("advisor-question");
const advisorReset = document.getElementById("advisor-reset");
const advisorSend = advisorForm.querySelector('button[type="submit"]');

async function advisorRequest(payload) {
    const response = await fetch("api/advisor-chat.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ...payload, csrf: advisorForm.elements.csrf.value }),
    });
    if (response.redirected) {
        throw new Error("Your session ended. Sign in again to continue.");
    }
    const data = await response.json();
    if (!response.ok) {
        throw new Error(data.error || "The advisor could not respond.");
    }
    return data;
}

function addMessage(author, text) {
    const article = document.createElement("article");
    const label = document.createElement("strong");
    const message = document.createElement("p");
    label.textContent = author;
    message.textContent = text;
    message.dir = "auto";
    article.append(label, message);
    advisorMessages.append(article);
    return article;
}

function renderAnswer(data) {
    const article = addMessage("Daleel", data.answer);
    if (data.clarification_question && !data.answer.includes(data.clarification_question)) {
        const clarification = document.createElement("p");
        clarification.dir = "auto";
        clarification.textContent = data.clarification_question;
        article.append(clarification);
    }
    for (const limitation of data.limitations || []) {
        const note = document.createElement("p");
        note.dir = "auto";
        note.textContent = limitation;
        article.append(note);
    }
    for (const source of data.sources || []) {
        const item = document.createElement("details");
        const title = document.createElement("summary");
        const excerpt = document.createElement("p");
        title.textContent = [source.document_name, source.page_start && "p. " + source.page_start, source.record_id]
            .filter(Boolean).join(" · ") || "Source";
        excerpt.textContent = source.excerpt || "";
        title.dir = excerpt.dir = "auto";
        item.append(title, excerpt);
        if (/^https?:\/\//i.test(source.source_url || "")) {
            const link = document.createElement("a");
            link.href = source.source_url;
            link.textContent = "Open source";
            link.target = "_blank";
            link.rel = "noopener noreferrer";
            item.append(link);
        }
        article.append(item);
    }
}

async function runAdvisorAction(message, action) {
    advisorStatus.textContent = message;
    advisorSend.disabled = advisorReset.disabled = true;
    try {
        await action();
        advisorStatus.textContent = "";
    } catch (error) {
        advisorStatus.textContent = error instanceof SyntaxError
            ? "The advisor could not respond. Try again later."
            : error.message;
    } finally {
        advisorSend.disabled = advisorReset.disabled = false;
    }
}

advisorForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    const question = advisorQuestion.value.trim();
    if (!question || advisorSend.disabled) return;
    await runAdvisorAction("Daleel is preparing an answer…", async () => {
        const answer = await advisorRequest({ question, language: advisorForm.elements.language.value });
        addMessage("You", question);
        renderAnswer(answer);
        if (advisorQuestion.value.trim() === question) advisorQuestion.value = "";
    });
});

advisorReset.addEventListener("click", () => {
    runAdvisorAction("Starting a new conversation…", async () => {
        await advisorRequest({ action: "reset" });
        advisorMessages.replaceChildren();
        advisorQuestion.focus();
    });
});
