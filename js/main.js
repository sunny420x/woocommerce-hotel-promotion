function initProduct() {
    const checkedBoxes = document.querySelectorAll('input[type="checkbox"]:checked');
    let items = []
    checkedBoxes.forEach(item => {
        items.push(item.value)
    })
    document.getElementsByName('rooms')[0].value = items.join(",");
}