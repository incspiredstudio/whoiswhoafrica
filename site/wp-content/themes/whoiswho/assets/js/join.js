/* The Join form (REQ-277): "A person" or "An organisation" shows only the fields for that kind, and the hidden ones are not sent.
   "This is me" fills the sender's name from the profile name while it is empty. Without this script every field shows and the
   server keeps only the ones that fit the kind, so the form still works. */

function setUp(form) {
  const kinds = form.querySelectorAll("input[name='kind']");
  const blocks = form.querySelectorAll("[data-join-for]");

  function show() {
    const chosen = form.querySelector("input[name='kind']:checked");
    const kind = chosen ? chosen.value : "";
    blocks.forEach((block) => {
      const on = kind !== "" && block.getAttribute("data-join-for") === kind;
      block.hidden = !on;
      block.querySelectorAll("input, select, textarea").forEach((field) => {
        field.disabled = !on;
      });
    });
  }

  kinds.forEach((radio) => radio.addEventListener("change", show));
  show();

  const self = form.querySelector("input[name='relationship'][value='self']");
  const name = form.querySelector("#f-name");
  const yours = form.querySelector("#f-your_name");
  if (self && name && yours) {
    self.addEventListener("change", () => {
      const chosen = form.querySelector("input[name='kind']:checked");
      if (self.checked && yours.value === "" && chosen && chosen.value === "person") {
        yours.value = name.value;
      }
    });
  }
}

document.querySelectorAll("[data-join]").forEach(setUp);
