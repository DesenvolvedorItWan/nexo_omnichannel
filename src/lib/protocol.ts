// SQL BIGINT travels as decimal text to preserve all digits in the browser.
export function numberOf(code?:string|number|null):string {
  const value=String(code??'')
  return /^[1-9]\d*$/.test(value)?value:'—'
}
