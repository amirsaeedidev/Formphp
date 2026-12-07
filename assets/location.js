(() => {
  "use strict";
  const opener=document.getElementById("openLocationDrawer"),dialog=document.getElementById("locationDrawer"),closer=document.getElementById("closeLocationDrawer");
  if(!opener||!dialog||!closer)return;
  const reduced=window.matchMedia?.("(prefers-reduced-motion: reduce)").matches;
  let returnFocus=null,closing=false;
  function openDrawer(){
    if(dialog.open)return;returnFocus=document.activeElement;dialog.showModal();
    requestAnimationFrame(()=>dialog.classList.add("is-open"));
    setTimeout(()=>closer.focus({preventScroll:true}),reduced?0:180);
  }
  function closeDrawer(){
    if(!dialog.open||closing)return;closing=true;dialog.classList.remove("is-open");
    setTimeout(()=>{dialog.close();closing=false;if(returnFocus instanceof HTMLElement)returnFocus.focus({preventScroll:true});},reduced?0:260);
  }
  function fallbackCopy(text){const area=document.createElement("textarea");area.value=text;area.setAttribute("readonly","");area.style.cssText="position:fixed;opacity:0;pointer-events:none";document.body.append(area);area.select();try{document.execCommand("copy")}catch{}area.remove()}
  function copyDestination(text){if(navigator.clipboard&&window.isSecureContext)navigator.clipboard.writeText(text).catch(()=>fallbackCopy(text));else fallbackCopy(text)}
  opener.addEventListener("click",openDrawer);closer.addEventListener("click",closeDrawer);
  dialog.addEventListener("click",event=>{if(event.target===dialog)closeDrawer()});
  dialog.addEventListener("cancel",event=>{event.preventDefault();closeDrawer()});
  dialog.querySelectorAll(".navigation-app").forEach(link=>link.addEventListener("click",()=>{
    if(link.dataset.copyDestination!=="1")return;
    const destination=link.dataset.destination||"";
    copyDestination(destination);
    const toast=document.getElementById("toast");if(toast){toast.textContent="مختصات و آدرس مقصد کپی شد.";toast.classList.add("is-visible");setTimeout(()=>toast.classList.remove("is-visible"),2400)}
  }));
})();
